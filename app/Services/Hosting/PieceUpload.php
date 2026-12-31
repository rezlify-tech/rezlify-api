<?php

namespace App\Services\Hosting;

use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * A website file sent in small pieces, because the web app cannot pass more than a few MB in one request.
 */
class PieceUpload
{
    /** One piece, in bytes. The web app is told this and sends exactly this much (the last piece is smaller). */
    public const CHUNK = 3 * 1024 * 1024;

    /** @return array{id: string, chunk_size: int, chunks: int} */
    public static function start(string $userId, string $name, int $size): array
    {
        self::sweep($userId);

        $id = Str::lower((string) Str::ulid());
        $chunks = (int) ceil($size / self::CHUNK);
        Storage::disk('local')->put(self::dir($userId, $id).'/meta.json', json_encode(['name' => $name, 'size' => $size, 'chunks' => $chunks]));

        return ['id' => $id, 'chunk_size' => self::CHUNK, 'chunks' => $chunks];
    }

    /** @return array{name: string, size: int, chunks: int} */
    public static function meta(string $userId, string $id): array
    {
        $raw = preg_match('/^[a-z0-9]{26}$/', $id) ? Storage::disk('local')->get(self::dir($userId, $id).'/meta.json') : null;
        if (! $raw) {
            throw ValidationException::withMessages(['file' => 'That upload has expired. Choose your file again.']);
        }

        return json_decode($raw, true);
    }

    public static function put(string $userId, string $id, int $index, string $body): void
    {
        $meta = self::meta($userId, $id);
        abort_if($index < 0 || $index >= $meta['chunks'], 422, 'That piece does not belong to this upload.');
        $expected = $index === $meta['chunks'] - 1 ? $meta['size'] - self::CHUNK * ($meta['chunks'] - 1) : self::CHUNK;
        abort_unless(strlen($body) === $expected, 422, 'That piece arrived incomplete. Please try again.');

        Storage::disk('local')->put(self::dir($userId, $id)."/{$index}.part", $body);
    }

    /** Joins the pieces into a temporary file; the caller removes it. */
    public static function join(string $userId, string $id): string
    {
        $meta = self::meta($userId, $id);
        $local = Storage::disk('local');
        $joined = tempnam(sys_get_temp_dir(), 'site');
        $out = fopen($joined, 'wb');
        for ($i = 0; $i < $meta['chunks']; $i++) {
            $piece = $local->readStream(self::dir($userId, $id)."/{$i}.part");
            if (! $piece) {
                fclose($out);
                @unlink($joined);
                throw ValidationException::withMessages(['file' => 'Some of the file did not arrive. Please send it again.']);
            }
            stream_copy_to_stream($piece, $out);
            fclose($piece);
        }
        fclose($out);

        return $joined;
    }

    public static function discard(string $userId, string $id): void
    {
        if (preg_match('/^[a-z0-9]{26}$/', $id)) {
            Storage::disk('local')->deleteDirectory(self::dir($userId, $id));
        }
    }

    /** Uploads started more than a day ago and never published. */
    private static function sweep(string $userId): void
    {
        $local = Storage::disk('local');
        foreach ($local->directories("hosted-uploads/{$userId}") as $dir) {
            if ($local->exists("{$dir}/meta.json") && $local->lastModified("{$dir}/meta.json") < now()->subDay()->getTimestamp()) {
                $local->deleteDirectory($dir);
            }
        }
    }

    private static function dir(string $userId, string $id): string
    {
        return "hosted-uploads/{$userId}/{$id}";
    }
}
