<?php

namespace App\Services\Rezai;

use Illuminate\Support\Facades\File;

/** Turns a request into a website's files, or changes the files of one. */
class SiteBuilder
{
    /** Asking for small edits means a change is written in seconds, not by writing the files all over again. */
    private const EDITS = <<<'TEXT'
    Change the website as asked at the end. Write as little as possible: do not send back a whole file that already exists.
    For a small change to an existing file, answer in this shape instead of a whole file:

    === EDIT: styles.css ===
    <<<<<<< FIND
    lines copied exactly from the file now, enough of them to match only one place
    =======
    the lines that replace them
    >>>>>>> END
    === END EDIT ===

    One EDIT section can hold several FIND blocks. Use a whole FILE section only for a new file, or when most of a file changes.
    Send nothing for files that stay the same.

    Start with the PLAN section and end with the NOTE section, as described above, both about this change only.

    What the person asks for:

    TEXT;

    /**
     * @param  array<string, string>  $current  the website's text files now, when changing it
     * @param  list<array{role: string, path: string}>  $pictures  added with this request: their photos, or a look to follow
     * @param  list<string>  $theirs  names of their photos already on the website
     * @return array{files: array<string, string>, changed: list<string>, input: int, output: int}
     */
    public static function build(string $request, string $model, array $current = [], ?\Closure $onText = null, array $pictures = [], array $theirs = []): array
    {
        $images = [];
        foreach ($pictures as $picture) {
            if ($words = Documents::forModel($picture)) {
                $images[] = $words;

                continue;
            }
            $images[] = [
                'label' => $picture['role'] === 'look'
                    ? 'A design to follow closely. Rebuild its arrangement as faithfully as you can: the menu, how the opening is split, insets and margins, shapes and decorations (draw small ones with CSS or inline SVG), the kind of form and buttons, the type style and sizes, the colours, and what follows in what order. The words are yours: never copy its business name, logo, sentences, photos or figures; write the website from what the person asked. Where it shows a person and the owner gave no photo of their own, ask for a stock photo of one person on a plain light background and let it sit inside the design. If it is the sign-in or payment page of a bank or another real organisation, refuse.'
                    : 'The owner\'s own picture. Use it where it fits, with exactly src="'.Pictures::name($picture['path']).'". It is their photo, product or logo: do not invent facts about what it shows. Use stock photos only where none of theirs fits.',
                'mime' => str_ends_with($picture['path'], '.png') ? 'image/png' : 'image/jpeg',
                'data' => base64_encode((string) file_get_contents($picture['path'])),
            ];
        }
        if ($theirs !== []) {
            $request .= "\n\n(The owner's photos already on the website: ".implode(', ', $theirs).'.)';
        }

        $system = (string) file_get_contents(resource_path('rezai/guide.md'));

        if ($current === []) {
            $answer = Llm::write($model, $system, "What the person asks for:\n".$request, $onText, config('rezai.thinking'), $images);
            $changed = self::read($answer['text']);
        } else {
            $now = "This is the website now:\n\n";
            foreach ($current as $path => $body) {
                $now .= "=== FILE: {$path} ===\n{$body}\n=== END FILE ===\n\n";
            }
            $thinking = config('rezai.thinking_changes');
            $answer = Llm::write($model, $system, $now.self::EDITS.$request, $onText, $thinking, $images);
            try {
                $changed = self::read($answer['text'], $current);
            } catch (EditMisfit) {
                // Rare: ask once more, for the changed files whole.
                $again = Llm::write($model, $system, $now."Change it as follows, and return only the files that change or are new, each one whole:\n".$request, $onText, $thinking, $images);
                $answer = ['text' => $again['text'], 'input' => $answer['input'] + $again['input'], 'output' => $answer['output'] + $again['output']];
                $changed = self::read($again['text']);
            }
        }
        $files = $changed + $current;
        self::check($files);

        return ['files' => $files, 'changed' => array_keys($changed), 'input' => $answer['input'], 'output' => $answer['output']] + self::note($answer['text']);
    }

    /**
     * What the builder has to say about its work: a short name for it, and a few lines for the owner.
     *
     * @return array{title: string, note: string}
     */
    public static function note(string $text): array
    {
        if (! preg_match('/^=== NOTE ===[ \t]*\r?\n(.*?)\r?\n=== END NOTE ===/ms', $text, $found)) {
            return ['title' => '', 'note' => ''];
        }
        $note = trim(str_replace(["\r\n", '**', '`'], ["\n", '', ''], $found[1]));
        $title = '';
        if (preg_match('/^TITLE:[ \t]*([^\n]*)\n?/i', $note, $first)) {
            $title = mb_substr(trim($first[1], " \t.\"'"), 0, 60);
            $note = trim(substr($note, strlen($first[0])));
        }

        return ['title' => $title, 'note' => mb_strimwidth($note, 0, 1200, '…')];
    }

    /**
     * @param  array<string, string>  $current  the files that edits apply to
     * @return array<string, string> the new and changed files, whole
     */
    public static function read(string $text, array $current = []): array
    {
        $text = preg_replace('/^=== PLAN ===.*?^=== END PLAN ===/ms', '', $text, 1);
        if (preg_match('/^\s*=== REFUSE: (.+?) ===/s', $text, $no)) {
            throw new RezaiProblem(trim($no[1]));
        }
        preg_match_all('/^=== (FILE|EDIT): ([^\r\n]+?) ===\r?\n(.*?)\r?\n=== END \1 ===/ms', $text, $found, PREG_SET_ORDER);
        $files = [];
        foreach ($found as [, $kind, $path, $body]) {
            $path = preg_replace('#^\./#', '', trim($path));
            if (! preg_match('#^([a-z0-9_-]+/){0,3}[a-z0-9_-]+\.(html|css|js|svg|json|txt)$#i', $path)) {
                throw new RezaiProblem('The answer held a file with a name we cannot use.');
            }
            $files[$path] = $kind === 'FILE' ? $body."\n" : self::edit($files[$path] ?? $current[$path] ?? null, $body);
        }
        if ($files === []) {
            throw new RezaiProblem('The model did not answer with website files. Try again.');
        }

        return $files;
    }

    /** Applies the FIND and replace blocks. Each FIND must match exactly one place. */
    private static function edit(?string $file, string $blocks): string
    {
        $blocks = str_replace("\r\n", "\n", $blocks);
        preg_match_all('/^<<<<<<< FIND\n(.*?)\n=======\n(?:(.*?)\n)??>>>>>>> END$/ms', $blocks, $found, PREG_SET_ORDER);
        if ($file === null || $found === []) {
            throw new EditMisfit('The change could not be applied. Please try again.');
        }
        $file = str_replace("\r\n", "\n", $file);
        foreach ($found as $block) {
            $find = $block[1];
            if ($find === '' || substr_count($file, $find) !== 1) {
                throw new EditMisfit('The change could not be applied. Please try again.');
            }
            $file = substr_replace($file, $block[2] ?? '', strpos($file, $find), strlen($find));
        }

        return $file;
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
     * @return array{files: int, bytes: int, missing: array<string, string>}
     */
    public static function save(array $files, string $to, ?string $previous = null, array $own = []): array
    {
        File::ensureDirectoryExists($to, 0755);
        if ($previous && is_dir($previous.'/images')) {
            File::copyDirectory($previous.'/images', $to.'/images');
        }
        foreach ($own as $path) {
            File::ensureDirectoryExists($to.'/images', 0755);
            File::copy($path, $to.'/'.Pictures::name($path));
        }

        $photos = [];
        $used = [];
        $missing = [];
        foreach ($files as $path => $body) {
            $up = str_repeat('../', substr_count($path, '/'));
            $body = preg_replace_callback('/(["\'(])stock:([^"\'()]{2,120})(["\')])/', function ($m) use (&$photos, &$used, &$missing, $to, $up) {
                $words = trim($m[2]);
                $photos[$words] ??= self::photo($words, $to, count($photos), $missing, $used);

                return $m[1].$up.$photos[$words].$m[3];
            }, $body);
            File::ensureDirectoryExists(dirname($to.'/'.$path), 0755);
            File::put($to.'/'.$path, $body);
        }

        $all = File::allFiles($to);

        return ['files' => count($all), 'bytes' => (int) array_sum(array_map(fn ($f) => $f->getSize(), $all)), 'missing' => $missing];
    }

    /** Downloads one photo and says where it is. A plain grey picture stands in when none can be had. */
    private static function photo(string $words, string $to, int $n, array &$missing, array &$used): string
    {
        File::ensureDirectoryExists($to.'/images', 0755);
        $got = $n < config('rezai.max_photos') ? Photos::get($words, $used) : ['body' => null, 'why' => ['too many photos asked for']];
        if ($got['body'] !== null) {
            $used[] = $got['id'];
            $name = 'images/'.substr(md5($words), 0, 10).'.jpg';
            File::put($to.'/'.$name, $got['body']);

            return $name;
        }
        $missing[$words] = implode('; ', $got['why']);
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
