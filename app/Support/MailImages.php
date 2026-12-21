<?php

namespace App\Support;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

/**
 * Pictures for emails. Mail apps cannot show attached files inside an email, so each picture is
 * stored on the server and sent as a public address. Saved as JPEG (every mail app shows it),
 * at most 1200 pixels wide, so emails stay light. Animated GIFs are kept as they are.
 */
class MailImages
{
    /** @return array{url: string, width: ?int, height: ?int} */
    public static function store(UploadedFile $file): array
    {
        $disk = Storage::disk(ImageStore::disk());
        $width = $height = null;

        try {
            $isGif = strtolower((string) $file->getClientOriginalExtension()) === 'gif';
            if (! $isGif && class_exists(\Intervention\Image\ImageManager::class) && extension_loaded('gd')) {
                $manager = new \Intervention\Image\ImageManager(new \Intervention\Image\Drivers\Gd\Driver);
                $image = $manager->read($file->getRealPath());
                $image->scaleDown(1200, 2400);
                $path = 'mail/'.Str::lower((string) Str::ulid()).'.jpg';
                $disk->put($path, (string) $image->toJpeg(82), 'public');
                $width = $image->width();
                $height = $image->height();

                return ['url' => self::absolute($disk->url($path)), 'width' => $width, 'height' => $height];
            }
        } catch (Throwable $e) {
            report($e);
        }

        $path = $disk->putFile('mail', $file, 'public');
        $size = @getimagesize($file->getRealPath()) ?: [null, null];

        return ['url' => self::absolute($disk->url($path)), 'width' => $size[0], 'height' => $size[1]];
    }

    private static function absolute(string $url): string
    {
        return str_starts_with($url, '/') ? rtrim((string) config('app.url'), '/').$url : $url;
    }
}
