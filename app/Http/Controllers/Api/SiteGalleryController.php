<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\SiteGallery;
use App\Models\SiteGalleryPhoto;
use App\Support\ImageStore;
use App\Support\OwnerSite;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** Client galleries: the photographer's side (make a project, upload, share) and the client's side (view, download). */
class SiteGalleryController extends Controller
{
    /* ------------------------------ photographer ------------------------------ */

    public function index(Request $request): JsonResponse
    {
        $site = OwnerSite::resolve($request);

        return response()->json(['data' => $site->galleries()->with('photos', 'site')->get()->map(fn (SiteGallery $g) => $g->present(true))->all()]);
    }

    public function store(Request $request): JsonResponse
    {
        $site = OwnerSite::resolve($request);
        $data = $this->rules($request, true);

        $gallery = $site->galleries()->create($data)->load('photos', 'site');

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

            if ($count >= $locked->photo_limit) {
                throw ValidationException::withMessages([
                    'photo' => "This project holds up to {$locked->photo_limit} pictures. Add more room to keep going.",
                ]);
            }

            $folder = "sites/{$locked->site_id}/galleries/{$locked->id}";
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

        return response()->json(['data' => $photo->present() + ['photo_count' => $gallery->photos()->count()]], 201);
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

    public function view(string $token): JsonResponse
    {
        return response()->json(['data' => $this->open($token)->load('photos', 'site')->present()]);
    }

    public function download(string $token, int $photoId)
    {
        $gallery = $this->open($token);
        abort_if($gallery->download === 'off', 403, 'The photographer has turned downloads off for this project.');

        $photo = $gallery->photos()->whereKey($photoId)->firstOrFail();
        $original = $gallery->download === 'original' && $photo->original_path;
        $path = $original ? $photo->original_path : $photo->path;

        $ext = pathinfo($path, PATHINFO_EXTENSION) ?: 'jpg';
        $base = pathinfo((string) ($photo->original_name ?: 'photo'), PATHINFO_FILENAME);
        $name = preg_replace('/[^A-Za-z0-9 ._-]/', '', $base) ?: 'photo';

        return Storage::disk(ImageStore::disk())->response($path, "{$name}.{$ext}", [], 'attachment');
    }

    /* --------------------------------- helpers -------------------------------- */

    private function rules(Request $request, bool $creating): array
    {
        $required = $creating ? 'required' : 'sometimes';

        return $request->validate([
            'title' => [$required, 'string', 'max:120'],
            'download' => ['sometimes', Rule::in(SiteGallery::DOWNLOADS)],
            'event_date' => ['sometimes', 'nullable', 'date'],
            'is_active' => ['sometimes', 'boolean'],
        ]);
    }

    private function mine(Request $request, int $id): SiteGallery
    {
        return OwnerSite::resolve($request)->galleries()->with('photos', 'site')->whereKey($id)->firstOrFail();
    }

    /** A project the client may open: it exists and the photographer has not switched it off. */
    private function open(string $token): SiteGallery
    {
        return SiteGallery::where('token', $token)->where('is_active', true)->firstOrFail();
    }

    private function forget($disk, SiteGalleryPhoto $photo): void
    {
        foreach (array_filter([$photo->path, $photo->original_path]) as $path) {
            $disk->delete($path);
        }
    }
}
