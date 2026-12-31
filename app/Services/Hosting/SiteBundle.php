<?php

namespace App\Services\Hosting;

use Illuminate\Support\Facades\File;
use Illuminate\Validation\ValidationException;
use ZipArchive;

/** Turns what someone pasted or uploaded into a folder of plain web files, safely. */
class SiteBundle
{
    /** The only kinds of file a site may hold. */
    private const ALLOWED = [
        'html', 'htm', 'css', 'js', 'mjs', 'json', 'map', 'txt', 'xml', 'csv', 'webmanifest', 'wasm',
        'svg', 'png', 'jpg', 'jpeg', 'gif', 'webp', 'avif', 'ico',
        'woff', 'woff2', 'ttf', 'otf', 'eot',
        'mp3', 'mp4', 'webm', 'ogg', 'wav', 'pdf', 'glb', 'gltf', 'bin',
    ];

    /** Server code: say so instead of quietly leaving it out. */
    private const SERVER = ['php', 'phtml', 'phar', 'py', 'rb', 'cgi', 'pl', 'asp', 'aspx', 'jsp'];

    public const NEEDS_BUILD = 'This project needs building first. Build it, then upload the "dist" folder.';

    /** @return array{files: int, bytes: int} */
    public static function paste(string $code, string $to): array
    {
        $trim = ltrim($code);
        if (! preg_match('/<(!doctype|html|head|body|div|main|section|h1|p|style|script|svg|canvas)\b/i', $trim)) {
            self::fail('code', 'This does not look like a web page. Ask your AI for a single HTML file, then paste it here.');
        }
        if (preg_match('/^\s*import\s.+from\s+[\'"]|^\s*export\s+default\s/m', preg_replace('/<script\b.*?<\/script>/is', '', $trim))) {
            self::fail('code', 'This is React code, not a web page yet. Ask your AI for a single HTML file, then paste it here.');
        }
        File::ensureDirectoryExists($to, 0755);
        File::put($to.'/index.html', $code);

        return ['files' => 1, 'bytes' => strlen($code)];
    }

    /** @return array{files: int, bytes: int} */
    public static function upload(string $path, string $originalName, string $to): array
    {
        $extension = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));

        if (in_array($extension, ['html', 'htm'], true)) {
            File::ensureDirectoryExists($to, 0755);
            File::copy($path, $to.'/index.html');

            return ['files' => 1, 'bytes' => (int) filesize($to.'/index.html')];
        }
        if ($extension !== 'zip') {
            self::fail('file', 'Upload an .html file, a .zip, or a folder.');
        }

        $zip = new ZipArchive;
        if ($zip->open($path, ZipArchive::RDONLY) !== true) {
            self::fail('file', 'We could not open that zip file.');
        }

        try {
            return self::unzip($zip, $to);
        } finally {
            $zip->close();
        }
    }

    /** @return array{files: int, bytes: int} */
    private static function unzip(ZipArchive $zip, string $to): array
    {
        if ($zip->numFiles > 20000) {
            self::fail('file', 'There are too many files. Upload only the built website.');
        }

        $entries = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = str_replace('\\', '/', (string) $zip->getNameIndex($i));
            if ($name === '' || str_ends_with($name, '/')) {
                continue;
            }
            $parts = explode('/', $name);
            if (str_starts_with($name, '/') || str_contains($name, "\0") || in_array('..', $parts, true) || in_array('.', $parts, true)) {
                self::fail('file', 'That zip holds a file with an unsafe name.');
            }
            // Hidden files (.env, .git) and tool folders are never published.
            if (array_filter($parts, fn ($p) => $p === '' || str_starts_with($p, '.') || $p === '__MACOSX' || $p === 'node_modules')) {
                continue;
            }
            $entries[$name] = $i;
        }

        // A zipped folder: drop the folder itself.
        while ($entries !== [] && ! isset($entries['index.html'])) {
            $tops = [];
            foreach (array_keys($entries) as $name) {
                $tops[str_contains($name, '/') ? strstr($name, '/', true) : ''] = true;
            }
            if (count($tops) !== 1 || isset($tops[''])) {
                break;
            }
            $entries = self::inside($entries, array_key_first($tops));
        }

        // A project with its source code: publish only what was built.
        if (isset($entries['package.json'])) {
            foreach (['dist', 'build', 'out'] as $folder) {
                if (isset($entries[$folder.'/index.html'])) {
                    $entries = self::inside($entries, $folder);
                    break;
                }
            }
            if (isset($entries['package.json']) && (! isset($entries['index.html'])
                || preg_match('#src=["\'](\.?/)?src/#', (string) $zip->getFromIndex($entries['index.html'], 200000)))) {
                self::fail('file', self::NEEDS_BUILD);
            }
        }

        foreach (array_keys($entries) as $name) {
            $extension = strtolower(pathinfo($name, PATHINFO_EXTENSION));
            if (in_array($extension, self::SERVER, true)) {
                self::fail('file', 'Server code like "'.basename($name).'" is not supported yet. Upload plain web files only.');
            }
            if (! in_array($extension, self::ALLOWED, true)) {
                unset($entries[$name]);
            }
        }

        if (! isset($entries['index.html'])) {
            self::fail('file', 'There is no index.html. Your website needs one: it is the first page people see.');
        }
        if (count($entries) > config('hosting.max_files')) {
            self::fail('file', 'A website can hold up to '.number_format(config('hosting.max_files')).' files.');
        }

        // Say the real size early. The count below still guards against a zip that understates it.
        $declared = array_sum(array_map(fn ($index) => (int) ($zip->statIndex($index)['size'] ?? 0), $entries));
        if ($declared > config('hosting.max_bytes')) {
            self::fail('file', 'Your website is '.number_format(ceil($declared / 1048576 * 10) / 10, 1).' MB after unzipping. The limit is '.intdiv(config('hosting.max_bytes'), 1024 * 1024).' MB.');
        }

        $total = 0;
        foreach ($entries as $name => $index) {
            $target = $to.'/'.$name;
            File::ensureDirectoryExists(dirname($target), 0755);
            $in = $zip->getStreamIndex($index);
            if (! $in) {
                self::fail('file', 'We could not read "'.basename($name).'" in that zip.');
            }
            $out = fopen($target, 'wb');
            // Count what really comes out: a zip can claim to be smaller than it is.
            while (! feof($in)) {
                $chunk = fread($in, 65536);
                if ($chunk === false) {
                    break;
                }
                $total += strlen($chunk);
                if ($total > config('hosting.max_bytes')) {
                    fclose($in);
                    fclose($out);
                    self::fail('file', 'Your website is bigger than '.intdiv(config('hosting.max_bytes'), 1024 * 1024).' MB after unzipping.');
                }
                fwrite($out, $chunk);
            }
            fclose($in);
            fclose($out);
        }

        return ['files' => count($entries), 'bytes' => $total];
    }

    /**
     * @param  array<string, int>  $entries
     * @return array<string, int>
     */
    private static function inside(array $entries, string $folder): array
    {
        $kept = [];
        foreach ($entries as $name => $index) {
            if (str_starts_with($name, $folder.'/')) {
                $kept[substr($name, strlen($folder) + 1)] = $index;
            }
        }

        return $kept;
    }

    private static function fail(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => $message]);
    }
}
