<?php

namespace App\Services\Rezai;

use App\Services\Stock\PexelsPhotos;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Throwable;

/** Turns a request into a website's files, or changes the files of one. */
class SiteBuilder
{
    /**
     * @param  array<string, string>  $current  the website's text files now, when changing it
     * @return array{files: array<string, string>, changed: list<string>, input: int, output: int}
     */
    public static function build(string $request, string $model, array $current = []): array
    {
        $prompt = "What the person asks for:\n".$request;
        if ($current !== []) {
            $prompt = "This is the website now:\n\n";
            foreach ($current as $path => $body) {
                $prompt .= "=== FILE: {$path} ===\n{$body}\n=== END FILE ===\n\n";
            }
            $prompt .= "Change it as follows, and return only the files that change or are new:\n".$request;
        }

        $answer = Llm::write($model, (string) file_get_contents(resource_path('rezai/guide.md')), $prompt);
        $changed = self::read($answer['text']);
        $files = $changed + $current;
        self::check($files);

        return ['files' => $files, 'changed' => array_keys($changed), 'input' => $answer['input'], 'output' => $answer['output']];
    }

    /** @return array<string, string> */
    public static function read(string $text): array
    {
        if (preg_match('/^\s*=== REFUSE: (.+?) ===/s', $text, $no)) {
            throw new RezaiProblem(trim($no[1]));
        }
        preg_match_all('/^=== FILE: ([^\r\n]+?) ===\r?\n(.*?)\r?\n=== END FILE ===/ms', $text, $found, PREG_SET_ORDER);
        $files = [];
        foreach ($found as [, $path, $body]) {
            $path = preg_replace('#^\./#', '', trim($path));
            if (! preg_match('#^([a-z0-9_-]+/){0,3}[a-z0-9_-]+\.(html|css|js|svg|json|txt)$#i', $path)) {
                throw new RezaiProblem('The answer held a file with a name we cannot use.');
            }
            $files[$path] = $body."\n";
        }
        if ($files === []) {
            throw new RezaiProblem('The model did not answer with website files. Try again.');
        }

        return $files;
    }

    /** @param  array<string, string>  $files */
    private static function check(array $files): void
    {
        if (! isset($files['index.html'])) {
            throw new RezaiProblem('The website has no index.html.');
        }
        if (count($files) > config('rezai.max_files') || array_sum(array_map('strlen', $files)) > config('rezai.max_bytes')) {
            throw new RezaiProblem('The website came out too big.');
        }
        foreach ($files as $body) {
            // Our sites never collect passwords, and never send what is typed to another server.
            if (preg_match('/type\s*=\s*["\']?password\b|<form[^>]+action\s*=\s*["\']?\s*(https?:)?\/\/(?!wa\.me)/i', $body)) {
                throw new RezaiProblem('The website asked for passwords or sent details elsewhere, so it was not saved.');
            }
        }
    }

    /**
     * Writes the files to $to, fetching the photos asked for as stock:words.
     *
     * @param  array<string, string>  $files
     * @param  string|null  $previous  the folder of the version being changed, whose photos are kept
     * @return array{files: int, bytes: int}
     */
    public static function save(array $files, string $to, ?string $previous = null): array
    {
        File::ensureDirectoryExists($to, 0755);
        if ($previous && is_dir($previous.'/images')) {
            File::copyDirectory($previous.'/images', $to.'/images');
        }

        $photos = [];
        foreach ($files as $path => $body) {
            $up = str_repeat('../', substr_count($path, '/'));
            $body = preg_replace_callback('/(["\'(])stock:([^"\'()]{2,120})(["\')])/', function ($m) use (&$photos, $to, $up) {
                $words = trim($m[2]);
                $photos[$words] ??= self::photo($words, $to, count($photos));

                return $m[1].$up.$photos[$words].$m[3];
            }, $body);
            File::ensureDirectoryExists(dirname($to.'/'.$path), 0755);
            File::put($to.'/'.$path, $body);
        }

        $all = File::allFiles($to);

        return ['files' => count($all), 'bytes' => (int) array_sum(array_map(fn ($f) => $f->getSize(), $all))];
    }

    /** Downloads one photo and says where it is. A plain grey picture stands in when none can be had. */
    private static function photo(string $words, string $to, int $n): string
    {
        File::ensureDirectoryExists($to.'/images', 0755);
        $pexels = app(PexelsPhotos::class);
        try {
            if ($pexels->enabled() && $n < config('rezai.max_photos')) {
                $first = $pexels->search($words, 1, 3, null)['photos'][0]['id'] ?? null;
                $found = $first ? $pexels->find($first) : null;
                $got = $found ? Http::timeout(20)->get($found['source']) : null;
                if ($got?->successful() && strlen($got->body()) < 3 * 1024 * 1024 && @getimagesizefromstring($got->body())) {
                    $name = 'images/'.substr(md5($words), 0, 10).'.jpg';
                    File::put($to.'/'.$name, $got->body());

                    return $name;
                }
            }
        } catch (Throwable $e) {
            report($e);
        }
        File::put($to.'/images/blank.svg', '<svg xmlns="http://www.w3.org/2000/svg" width="1200" height="800"><rect width="100%" height="100%" fill="#d9dbdf"/></svg>');

        return 'images/blank.svg';
    }

    /** @return array<string, string> the text files of a saved website */
    public static function open(string $folder): array
    {
        $files = [];
        if (is_dir($folder)) {
            foreach (File::allFiles($folder) as $file) {
                $path = str_replace('\\', '/', $file->getRelativePathname());
                if (preg_match('/\.(html|css|js|json|txt)$/i', $path) || (str_ends_with($path, '.svg') && ! str_starts_with($path, 'images/'))) {
                    $files[$path] = $file->getContents();
                }
            }
        }

        return $files;
    }
}
