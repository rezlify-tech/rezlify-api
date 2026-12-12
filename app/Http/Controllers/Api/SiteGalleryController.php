<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Site;
use App\Models\SiteGallery;
use App\Models\SiteGalleryPhoto;
use App\Support\ImageStore;
use App\Support\StreamingZip;
use Illuminate\Support\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/** Client galleries: the photographer's side (make a project, upload, share) and the client's side (view, download). */
class SiteGalleryController extends Controller
{
    /* ------------------------------ photographer ------------------------------ */

    public function index(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->galleries($request)->with('photos', 'site')->get()->map(fn (SiteGallery $g) => $g->present(true))->all()]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $this->rules($request, true);

        $gallery = new SiteGallery($data);
        $gallery->user_id = $request->user()->id;
        $gallery->save();
        $gallery->load('photos', 'site');

        return response()->json(['data' => $gallery->present(true)], 201);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        return response()->json(['data' => $this->mine($request, $id)->present(true)]);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $gallery = $this->mine($request, $id);
        $gallery->update($this->rules($request, false));

        return response()->json(['data' => $gallery->fresh(['photos', 'site'])->present(true)]);
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        $gallery = $this->mine($request, $id);
        $disk = Storage::disk(ImageStore::disk());

        foreach ($gallery->photos as $photo) {
            $this->forget($disk, $photo);
        }
        $gallery->delete();

        return response()->json(['data' => ['deleted' => true]]);
    }

    /** One picture. The web size is what everyone sees; the original is kept privately for the download setting. */
    public function upload(Request $request, int $id): JsonResponse
    {
        $gallery = $this->mine($request, $id);

        $request->validate(
            ['photo' => ['required', 'image', 'mimes:jpg,jpeg,png,webp', 'max:25600']],
            ['photo.image' => 'That file is not a picture. Use a JPG, PNG or WebP.', 'photo.mimes' => 'That file is not a picture. Use a JPG, PNG or WebP.', 'photo.max' => 'A photo can be up to 25 MB.'],
        );

        $file = $request->file('photo');

        $photo = DB::transaction(function () use ($gallery, $file) {
            $locked = SiteGallery::whereKey($gallery->id)->lockForUpdate()->firstOrFail();
            $count = $locked->photos()->count();

            if ($count >= $locked->effectiveLimit()) {
                throw ValidationException::withMessages([
                    'photo' => "This project holds up to {$locked->effectiveLimit()} pictures. Add more room to keep going.",
                ]);
            }

            $folder = "users/{$locked->user_id}/galleries/{$locked->id}";
            $saved = ImageStore::store($file, $folder);
            $original = Storage::disk(ImageStore::disk())->putFile("{$folder}/original", $file);

            return $locked->photos()->create([
                'path' => $saved['path'],
                'original_path' => $original ?: null,
                'original_name' => mb_substr((string) $file->getClientOriginalName(), 0, 160),
                'width' => $saved['width'],
                'height' => $saved['height'],
                'position' => $count,
            ]);
        });

        return response()->json(['data' => $photo->present(true) + ['photo_count' => $gallery->photos()->count()]], 201);
    }

    public function destroyPhoto(Request $request, int $id, int $photoId): JsonResponse
    {
        $gallery = $this->mine($request, $id);
        $photo = $gallery->photos()->whereKey($photoId)->firstOrFail();

        $this->forget(Storage::disk(ImageStore::disk()), $photo);
        $photo->delete();

        return response()->json(['data' => $gallery->fresh(['photos', 'site'])->present(true)]);
    }

    /* --------------------------------- client --------------------------------- */

    public function view(Request $request, string $token): JsonResponse
    {
        $gallery = $this->open($token);

        if (! $gallery->allows($request->header('X-Gallery-Access'))) {
            return $this->locked($gallery);
        }

        return response()->json(['data' => $gallery->load('photos', 'site', 'user.shop')->present()]);
    }

    /** Checks a PIN. The answer is the key to send as X-Gallery-Access from then on. */
    public function unlock(Request $request, string $token): JsonResponse
    {
        $gallery = $this->open($token);
        $data = $request->validate(['pin' => ['required', 'string', 'max:12']], ['pin.required' => 'Enter the PIN you were given.']);

        if ($gallery->hasPin() && ! hash_equals((string) $gallery->pin, $data['pin'])) {
            throw ValidationException::withMessages(['pin' => 'That PIN is not right.']);
        }

        return response()->json(['data' => ['access' => $gallery->hasPin() ? $gallery->accessKey() : '']]);
    }

    public function download(Request $request, string $token, int $photoId)
    {
        $gallery = $this->open($token);
        abort_unless($gallery->allows($request->header('X-Gallery-Access')), 401, 'This gallery is protected by a PIN.');
        abort_if($gallery->download === 'off', 403, 'The photographer has turned downloads off for this project.');

        $photo = $gallery->photos()->whereKey($photoId)->firstOrFail();
        $original = $gallery->download === 'original' && $photo->original_path;
        $path = $original ? $photo->original_path : $photo->path;

        $ext = pathinfo($path, PATHINFO_EXTENSION) ?: 'jpg';
        $base = pathinfo((string) ($photo->original_name ?: 'photo'), PATHINFO_FILENAME);
        $name = preg_replace('/[^A-Za-z0-9 ._-]/', '', $base) ?: 'photo';

        return Storage::disk(ImageStore::disk())->response($path, "{$name}.{$ext}", [], 'attachment');
    }

    /** A client hearts a picture, or takes the heart back. Saying the same thing twice changes nothing. */
    public function favourite(Request $request, string $token, int $photoId): JsonResponse
    {
        $gallery = $this->open($token);
        abort_unless($gallery->allows($request->header('X-Gallery-Access')), 401, 'This gallery is protected by a PIN.');
        abort_unless($gallery->allow_favourites, 403, 'Favourites are turned off for this project.');

        $data = $request->validate(['favourite' => ['required', 'boolean']]);
        $photo = $gallery->photos()->whereKey($photoId)->firstOrFail();

        $photo->update(['favourited_at' => $data['favourite'] ? ($photo->favourited_at ?? now()) : null]);

        return response()->json(['data' => [
            'id' => $photo->id,
            'favourite' => $photo->favourited_at !== null,
            'favourite_count' => $gallery->photos()->whereNotNull('favourited_at')->count(),
        ]]);
    }

    /** Every picture in one zip, in the size the photographer allows. Sent as it is made, so it starts at once. */
    public function downloadAll(Request $request, string $token): StreamedResponse
    {
        $gallery = $this->open($token);
        abort_unless($gallery->allows($request->header('X-Gallery-Access')), 401, 'This gallery is protected by a PIN.');
        abort_if($gallery->download === 'off', 403, 'The photographer has turned downloads off for this project.');

        $photos = $gallery->photos()->get();
        abort_if($photos->isEmpty(), 404, 'There are no pictures to download yet.');

        $disk = Storage::disk(ImageStore::disk());
        $original = $gallery->download === 'original';
        $file = (Str::slug($gallery->title) ?: 'gallery').'.zip';

        return response()->stream(function () use ($photos, $disk, $original) {
            @set_time_limit(0);

            $zip = new StreamingZip(function (string $piece) {
                echo $piece;
                flush();
            });
            $used = [];

            foreach ($photos as $index => $photo) {
                if (connection_aborted()) {
                    return;
                }

                $path = $original && $photo->original_path ? $photo->original_path : $photo->path;

                try {
                    $stream = $disk->readStream($path);
                } catch (Throwable) {
                    $stream = null;
                }
                if (! is_resource($stream)) {
                    continue; // A file that has gone missing should not spoil the rest.
                }

                $zip->addStream($this->zipName($photo, $path, $index, $used), $stream);
                fclose($stream);
            }

            $zip->finish();
        }, 200, [
            'Content-Type' => 'application/zip',
            'Content-Disposition' => HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, $file, 'gallery.zip'),
            'Cache-Control' => 'private, no-store',
            'X-Accel-Buffering' => 'no',
        ]);
    }

    /* --------------------------------- helpers -------------------------------- */

    /** A name for one picture inside the zip: its own name, kept plain, with " (2)" and so on when two share one. */
    private function zipName(SiteGalleryPhoto $photo, string $path, int $index, array &$used): string
    {
        $ext = pathinfo($path, PATHINFO_EXTENSION) ?: 'jpg';
        $base = preg_replace('/[^A-Za-z0-9 ._-]/', '', pathinfo((string) ($photo->original_name ?: ''), PATHINFO_FILENAME));
        $base = trim((string) $base) ?: 'photo '.($index + 1);

        $name = "{$base}.{$ext}";
        $n = 1;
        while (isset($used[strtolower($name)])) {
            $name = $base.' ('.(++$n).").{$ext}";
        }
        $used[strtolower($name)] = true;

        return $name;
    }

    private function rules(Request $request, bool $creating): array
    {
        $required = $creating ? 'required' : 'sometimes';

        $data = $request->validate([
            'title' => [$required, 'string', 'max:120'],
            'download' => ['sometimes', Rule::in(SiteGallery::DOWNLOADS)],
            'event_date' => ['sometimes', 'nullable', 'date'],
            'is_active' => ['sometimes', 'boolean'],
            'allow_favourites' => ['sometimes', 'boolean'],
            'showcase_site_id' => ['sometimes', 'nullable', 'string', 'size:26'],
            'pin' => ['sometimes', 'nullable', 'digits_between:4,6'],
            'expires_at' => ['sometimes', 'nullable', 'date', 'after_or_equal:today'],
        ], [
            'pin.digits_between' => 'The PIN must be 4 to 6 digits.',
            'expires_at.after_or_equal' => 'Pick today or a day after it.',
        ]);

        if (! empty($data['showcase_site_id']) && ! Site::query()->whereKey($data['showcase_site_id'])->where('user_id', $request->user()->id)->exists()) {
            throw ValidationException::withMessages(['showcase_site_id' => 'Pick one of your own websites.']);
        }

        // The photographer picks a day; the link works through the end of it.
        if (! empty($data['expires_at'])) {
            $data['expires_at'] = Carbon::parse($data['expires_at'])->endOfDay();
        }

        return $data;
    }

    /** Every project this person has, newest first. A website is not needed. */
    private function galleries(Request $request)
    {
        return SiteGallery::query()->where('user_id', $request->user()->id)->latest();
    }

    private function mine(Request $request, int $id): SiteGallery
    {
        return $this->galleries($request)->with('photos', 'site')->whereKey($id)->firstOrFail();
    }

    /** A project the client may open: it exists, the photographer has not switched it off, and it has not run out. */
    private function open(string $token): SiteGallery
    {
        $gallery = SiteGallery::where('token', $token)->where('is_active', true)->firstOrFail();
        abort_if($gallery->isExpired(), 410, 'This gallery has expired. Ask the photographer for a new link.');

        return $gallery;
    }

    /** Behind a PIN: says so and names only the photographer, nothing from inside the project. */
    private function locked(SiteGallery $gallery): JsonResponse
    {
        return response()->json([
            'message' => 'This gallery is protected by a PIN.',
            'pin_required' => true,
            'site' => ['title' => $gallery->byline()['title']],
        ], 401);
    }

    private function forget($disk, SiteGalleryPhoto $photo): void
    {
        foreach (array_filter([$photo->path, $photo->original_path]) as $path) {
            $disk->delete($path);
        }
    }
}
