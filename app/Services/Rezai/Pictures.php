<?php

namespace App\Services\Rezai;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

/**
 * Pictures a person adds to a request: their own photos, which go on the website, and screenshots of a look to follow,
 * which the builder only reads. They are kept out of public reach and cleared after two days.
 */
class Pictures
{
    public const MAX_PHOTOS = 8;

    public const MAX_LOOKS = 2;

    private const LONGEST = 1600;

    /** Saves a smaller, clean copy (no camera or location details) and returns its id. */
    public static function keep(string $userId, UploadedFile $file): string
    {
        if (! extension_loaded('gd')) {
            throw new RezaiProblem('Pictures cannot be added right now.');
        }
        $size = @getimagesize($file->getRealPath());
        if (! $size || $size[0] * $size[1] > 16_000_000) {
            throw new RezaiProblem('That picture is too large. Try a smaller one.');
        }
        $image = @imagecreatefromstring((string) file_get_contents($file->getRealPath()));
        if (! $image) {
            throw new RezaiProblem('We could not read that picture. Use a JPG, PNG or WebP.');
        }
        // PNG keeps a logo's see-through background; photos become JPG.
        $png = $size[2] === IMAGETYPE_PNG;
        if ($size[2] === IMAGETYPE_JPEG && function_exists('exif_read_data')) {
            $turn = [3 => 180, 6 => -90, 8 => 90][(int) (@exif_read_data($file->getRealPath())['Orientation'] ?? 1)] ?? 0;
            $image = $turn ? imagerotate($image, $turn, 0) : $image;
        }
        $scale = min(1, self::LONGEST / max(imagesx($image), imagesy($image)));
        $width = max(1, (int) round(imagesx($image) * $scale));
        $height = max(1, (int) round(imagesy($image) * $scale));
        $small = imagecreatetruecolor($width, $height);
        if ($png) {
            imagealphablending($small, false);
            imagesavealpha($small, true);
        }
        imagecopyresampled($small, $image, 0, 0, 0, 0, $width, $height, imagesx($image), imagesy($image));

        self::clear($userId);
        File::ensureDirectoryExists(self::folder($userId), 0755);
        $id = Str::lower((string) Str::ulid());
        $path = self::folder($userId).'/'.$id.($png ? '.png' : '.jpg');
        $png ? imagepng($small, $path, 8) : imagejpeg($small, $path, 82);

        return $id;
    }

    /** Where a person's picture is, or null when it is not theirs or has been cleared. */
    public static function find(string $userId, string $id): ?string
    {
        if (! preg_match('/^[0-9a-z]{26}$/', $id)) {
            return null;
        }
        foreach (['jpg', 'png'] as $type) {
            if (is_file($path = self::folder($userId).'/'.$id.'.'.$type)) {
                return $path;
            }
        }

        return null;
    }

    /** The name a photo has inside the website. */
    public static function name(string $path): string
    {
        return 'images/own-'.substr(pathinfo($path, PATHINFO_FILENAME), -10).'.'.pathinfo($path, PATHINFO_EXTENSION);
    }

    public static function forget(string $userId): void
    {
        File::deleteDirectory(self::folder($userId));
    }

    private static function clear(string $userId): void
    {
        if (is_dir(self::folder($userId))) {
            foreach (File::files(self::folder($userId)) as $file) {
                if ($file->getMTime() < now()->subDays(2)->getTimestamp()) {
                    File::delete($file->getPathname());
                }
            }
        }
    }

    private static function folder(string $userId): string
    {
        return rtrim(config('rezai.path'), '/').'/uploads/'.$userId;
    }
}
