<?php

namespace App\Support;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

/**
 * Saves an uploaded photo resized (at most 1600px) and compressed as WebP.
 * Falls back to the original file if image processing isn't available.
 */
class ImageStore
{
    public static function disk(): string
    {
        return (string) config('rezlify.listings.disk', 'public');
    }

    /** @return array{path: string, width: ?int, height: ?int} */
    public static function store(UploadedFile $file, string $folder, int $maxPx = 1600, int $quality = 80): array
    {
        $disk = Storage::disk(self::disk());

        try {
            if (class_exists(\Intervention\Image\ImageManager::class) && extension_loaded('gd')) {
                $manager = new \Intervention\Image\ImageManager(new \Intervention\Image\Drivers\Gd\Driver);
                $image = $manager->read($file->getRealPath());
                $image->scaleDown($maxPx, $maxPx);

                $path = trim($folder, '/').'/'.Str::lower((string) Str::ulid()).'.webp';
                $disk->put($path, (string) $image->toWebp($quality), 'public');

                return ['path' => $path, 'width' => $image->width(), 'height' => $image->height()];
            }
        } catch (Throwable $e) {
            report($e);
        }

        $path = $disk->putFile(trim($folder, '/'), $file, 'public');
        $size = @getimagesize($file->getRealPath()) ?: [null, null];

        return ['path' => $path, 'width' => $size[0], 'height' => $size[1]];
    }

    public static function url(?string $path): ?string
    {
        return $path ? Storage::disk(self::disk())->url($path) : null;
    }
}
