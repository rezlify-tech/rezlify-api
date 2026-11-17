<?php

namespace App\Http\Controllers\Api;

use App\Enums\ListingStatus;
use App\Http\Controllers\Controller;
use App\Models\Listing;
use App\Support\ImageStore;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * GET /api/listings/{id}/share.jpg : the picture shown when an ad is shared on WhatsApp, Facebook, X…
 * Our photos are WebP, which some apps won't preview, so this makes a 1200×630 JPEG of the cover photo
 * (made once, then kept on disk; a new cover photo gets a new file).
 */
class ShareImageController extends Controller
{
    public function __invoke(string $id): Response
    {
        $listing = Listing::query()
            ->with('coverPhoto')
            ->whereKey($id)
            ->whereIn('status', [ListingStatus::Active, ListingStatus::Sold])
            ->first();

        $photo = $listing?->coverPhoto;
        abort_unless($photo, 404);

        $disk = Storage::disk(ImageStore::disk());
        $path = "share/{$listing->id}-{$photo->id}.jpg";

        if (! $disk->exists($path)) {
            try {
                abort_unless(class_exists(\Intervention\Image\ImageManager::class) && extension_loaded('gd'), 404);
                $manager = new \Intervention\Image\ImageManager(new \Intervention\Image\Drivers\Gd\Driver);

                // The whole photo, centred on a soft background (nothing important gets cropped off).
                $source = $manager->read($disk->get($photo->path));
                $source->scaleDown(1200, 630);
                $canvas = $manager->create(1200, 630)->fill('#f3f2ed');
                $canvas->place((string) $source->toPng(), 'center');

                $disk->put($path, (string) $canvas->toJpeg(82), 'public');
            } catch (Throwable $e) {
                report($e);
                abort(404);
            }
        }

        return response($disk->get($path), 200, [
            'Content-Type' => 'image/jpeg',
            'Cache-Control' => 'public, max-age=86400',
        ]);
    }
}
