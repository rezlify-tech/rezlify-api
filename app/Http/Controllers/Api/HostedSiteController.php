<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\HostedSite;
use App\Services\Hosting\Hosting;
use App\Services\Hosting\Safety;
use App\Services\Hosting\PieceUpload;
use App\Services\Hosting\SiteBundle;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Throwable;

/** "Bring your own code": the owner's hosted websites. */
class HostedSiteController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        return response()->json(['data' => [
            'sites' => HostedSite::query()->where('user_id', $request->user()->id)->latest('updated_at')->get()->map->present()->all(),
            'limit' => config('hosting.sites_per_user'),
            'domain' => config('hosting.domain'),
        ]]);
    }

    /** GET /api/me/hosted-sites/check?name= */
    public function check(Request $request): JsonResponse
    {
        $problem = Hosting::nameProblem(strtolower(trim((string) $request->query('name'))));

        return response()->json(['data' => ['free' => $problem === null, 'message' => $problem ?? 'This address is free.']]);
    }

    /** POST /api/me/hosted-sites: a new website, from pasted code or an uploaded file. */
    public function store(Request $request): JsonResponse
    {
        $name = strtolower(trim((string) $request->input('name')));
        [$source, $write] = $this->content($request);

        if (HostedSite::query()->where('user_id', $request->user()->id)->count() >= config('hosting.sites_per_user')) {
            throw ValidationException::withMessages(['name' => 'You can have up to '.config('hosting.sites_per_user').' websites of your own code.']);
        }
        if ($problem = Hosting::nameProblem($name)) {
            throw ValidationException::withMessages(['name' => $problem]);
        }

        try {
            $site = HostedSite::create(['user_id' => $request->user()->id, 'name' => $name]);
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['name' => 'That address is taken.']);
        }

        try {
            Hosting::publish($site, $source, $write);
        } catch (Throwable $e) {
            // Nothing went live, so the address stays free.
            $site->delete();
            throw $e;
        }

        PieceUpload::discard($request->user()->id, (string) $request->input('upload'));

        return response()->json(['data' => $site->fresh()->present(true)], 201);
    }

    /** POST /api/me/hosted-sites/uploads: get ready to receive a file in pieces. */
    public function startUpload(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:200', 'regex:/\.(zip|html?)$/i'],
            'size' => ['required', 'integer', 'min:1', 'max:'.config('hosting.max_bytes')],
        ], [
            'name.regex' => 'Upload an .html file, a .zip, or a folder.',
            'size.max' => 'Your website is bigger than '.intdiv(config('hosting.max_bytes'), 1024 * 1024).' MB.',
        ]);

        return response()->json(['data' => PieceUpload::start($request->user()->id, $data['name'], (int) $data['size'])], 201);
    }

    /** One piece, as the raw body of the request. */
    public function piece(Request $request, string $upload, int $index): JsonResponse
    {
        PieceUpload::put($request->user()->id, $upload, $index, $request->getContent());

        return response()->json(['data' => ['received' => $index]]);
    }

    public function show(Request $request, string $id): JsonResponse
    {
        return response()->json(['data' => $this->mine($request, $id)->present(true)]);
    }

    /** POST /api/me/hosted-sites/{id}/versions: an update. */
    public function update(Request $request, string $id): JsonResponse
    {
        $site = $this->editable($request, $id);
        [$source, $write] = $this->content($request);
        Hosting::publish($site, $source, $write);
        PieceUpload::discard($request->user()->id, (string) $request->input('upload'));

        return response()->json(['data' => $site->fresh()->present(true)]);
    }

    public function restore(Request $request, string $id, int $number): JsonResponse
    {
        $site = $this->editable($request, $id);
        $site->versions()->where('number', $number)->firstOrFail();
        // A version from before a rule existed is looked at again.
        Safety::guard($site, Hosting::folder($site).'/v'.$number);
        $site->forceFill(['live_version' => $number, 'taken_down_at' => null])->save();
        Hosting::sync($site);

        return response()->json(['data' => $site->present(true)]);
    }

    public function takeDown(Request $request, string $id): JsonResponse
    {
        $site = $this->editable($request, $id);
        $site->forceFill(['taken_down_at' => now()])->save();
        Hosting::sync($site);

        return response()->json(['data' => $site->present(true)]);
    }

    /** DELETE /api/me/hosted-sites/{id}: gone for good. A site Rezlify removed stays on record. */
    public function destroy(Request $request, string $id): JsonResponse
    {
        $site = $this->mine($request, $id);
        abort_if($site->removed_at !== null, 403, 'Rezlify removed this website, so it cannot be deleted. Contact support.');
        Hosting::delete($site);

        return response()->json(['data' => ['deleted' => true]]);
    }

    private function mine(Request $request, string $id): HostedSite
    {
        return HostedSite::query()->where('user_id', $request->user()->id)->findOrFail($id);
    }

    private function editable(Request $request, string $id): HostedSite
    {
        $site = $this->mine($request, $id);
        abort_if($site->removed_at !== null, 403, 'Rezlify removed this website, so it cannot be changed. Contact support.');

        return $site;
    }

    /** @return array{0: string, 1: \Closure(string): array{files: int, bytes: int}} */
    private function content(Request $request): array
    {
        if ($request->file('file') !== null) {
            $request->validate(['file' => ['file', 'max:'.intdiv(config('hosting.max_bytes'), 1024)]], [
                'file.max' => 'Your website is bigger than '.intdiv(config('hosting.max_bytes'), 1024 * 1024).' MB.',
            ]);
            $file = $request->file('file');

            return ['upload', fn (string $to) => SiteBundle::upload($file->getRealPath(), $file->getClientOriginalName(), $to)];
        }

        if ($upload = (string) $request->input('upload')) {
            $user = $request->user()->id;
            $meta = PieceUpload::meta($user, $upload);

            return ['upload', function (string $to) use ($user, $upload, $meta) {
                $joined = PieceUpload::join($user, $upload);
                try {
                    return SiteBundle::upload($joined, $meta['name'], $to);
                } finally {
                    @unlink($joined);
                }
            }];
        }

        $code = (string) $request->input('code');
        if (trim($code) === '') {
            throw ValidationException::withMessages(['code' => 'Paste your code or choose a file first.']);
        }
        if (strlen($code) > config('hosting.max_paste_bytes')) {
            throw ValidationException::withMessages(['code' => 'That is too much to paste. Upload it as a file instead.']);
        }

        return ['paste', fn (string $to) => SiteBundle::paste($code, $to)];
    }
}
