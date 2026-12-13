<?php

namespace App\Support;

/**
 * The King James Version, kept on our own server (it is in the public domain). The AI only ever says WHICH passage the
 * preacher meant; the words always come from here, so a verse can never be misquoted by the model.
 */
class Bible
{
    /** The most verses one insertion may hold. */
    public const MAX_VERSES = 15;

    private const ALIASES = [
        'gen' => 'Genesis', 'ge' => 'Genesis', 'gn' => 'Genesis', 'ex' => 'Exodus', 'exo' => 'Exodus', 'exod' => 'Exodus',
        'lev' => 'Leviticus', 'lv' => 'Leviticus', 'num' => 'Numbers', 'nu' => 'Numbers', 'deut' => 'Deuteronomy', 'dt' => 'Deuteronomy',
        'josh' => 'Joshua', 'jos' => 'Joshua', 'judg' => 'Judges', 'jdg' => 'Judges', 'jud' => 'Judges', 'jude' => 'Jude',
        '1 sam' => '1 Samuel', '2 sam' => '2 Samuel', '1 ki' => '1 Kings', '2 ki' => '2 Kings', '1 chron' => '1 Chronicles', '2 chron' => '2 Chronicles',
        'neh' => 'Nehemiah', 'est' => 'Esther', 'psalm' => 'Psalms', 'ps' => 'Psalms', 'psa' => 'Psalms', 'pslm' => 'Psalms',
        'prov' => 'Proverbs', 'pr' => 'Proverbs', 'eccl' => 'Ecclesiastes', 'eccles' => 'Ecclesiastes', 'ecc' => 'Ecclesiastes',
        'song' => 'Song of Solomon', 'songs' => 'Song of Solomon', 'song of songs' => 'Song of Solomon', 'sos' => 'Song of Solomon', 'canticles' => 'Song of Solomon',
        'isa' => 'Isaiah', 'jer' => 'Jeremiah', 'lam' => 'Lamentations', 'ezek' => 'Ezekiel', 'eze' => 'Ezekiel', 'dan' => 'Daniel',
        'hos' => 'Hosea', 'obad' => 'Obadiah', 'mic' => 'Micah', 'nah' => 'Nahum', 'hab' => 'Habakkuk', 'zeph' => 'Zephaniah', 'zep' => 'Zephaniah',
        'hag' => 'Haggai', 'zech' => 'Zechariah', 'zec' => 'Zechariah', 'mal' => 'Malachi',
        'matt' => 'Matthew', 'mt' => 'Matthew', 'mk' => 'Mark', 'lk' => 'Luke', 'jn' => 'John', 'rom' => 'Romans', 'ro' => 'Romans',
        '1 cor' => '1 Corinthians', '2 cor' => '2 Corinthians', 'gal' => 'Galatians', 'eph' => 'Ephesians', 'phil' => 'Philippians', 'php' => 'Philippians',
        'col' => 'Colossians', '1 thess' => '1 Thessalonians', '2 thess' => '2 Thessalonians', '1 tim' => '1 Timothy', '2 tim' => '2 Timothy',
        'tit' => 'Titus', 'philem' => 'Philemon', 'phm' => 'Philemon', 'heb' => 'Hebrews', 'jas' => 'James', 'jm' => 'James',
        '1 pet' => '1 Peter', '2 pet' => '2 Peter', '1 jn' => '1 John', '2 jn' => '2 John', '3 jn' => '3 John',
        'rev' => 'Revelation', 'revelations' => 'Revelation', 'acts of the apostles' => 'Acts',
    ];

    /** @var list<array{n: string, c: list<list<string>>}>|null */
    private static ?array $data = null;

    /** @return list<array{n: string, c: list<list<string>>}> */
    private static function data(): array
    {
        if (self::$data === null) {
            $file = resource_path('bible/kjv.json');
            self::$data = is_file($file) ? (array) json_decode((string) file_get_contents($file), true) : [];
        }

        return self::$data;
    }

    private static function bookByName(string $raw): ?array
    {
        $name = mb_strtolower(trim($raw));
        $name = preg_replace('/^(the\s+)?(book\s+of\s+)?/u', '', $name);
        $name = str_replace('.', '', (string) $name);
        $name = preg_replace(['/^(first|1st|i)\s+/u', '/^(second|2nd|ii)\s+/u', '/^(third|3rd|iii)\s+/u'], ['1 ', '2 ', '3 '], $name);
        $name = trim((string) preg_replace('/\s+/u', ' ', (string) $name));
        $name = (string) preg_replace('/^([123])(?=[a-z])/u', '$1 ', $name);
        if ($name === '') {
            return null;
        }

        $books = self::data();
        foreach ($books as $b) {
            if (mb_strtolower($b['n']) === $name) {
                return $b;
            }
        }
        $alias = self::ALIASES[$name] ?? null;
        if ($alias) {
            foreach ($books as $b) {
                if ($b['n'] === $alias) {
                    return $b;
                }
            }
        }
        if (mb_strlen($name) >= 3) {
            $hits = array_values(array_filter($books, fn ($b) => str_starts_with(mb_strtolower($b['n']), $name)));
            if (count($hits) === 1) {
                return $hits[0];
            }
        }

        return null;
    }

    /**
     * The passage a reference like "John 3:16", "Genesis 1:1-3" or "Psalm 23" points to, or null when it is not a real passage
     * (or is too long). A whole chapter is allowed only when it is short.
     *
     * @return array{label: string, text: string}|null
     */
    public static function lookup(string $ref): ?array
    {
        $ref = trim(str_replace(['–', '—', '‑'], '-', $ref));
        if (! preg_match('/^(.+?)\s+(\d{1,3})(?:\s*(?::|\.|,|\s+verses?\s+|\s+v\.?\s*)\s*(\d{1,3})(?:\s*-\s*(\d{1,3}))?)?$/iu', $ref, $m)) {
            return null;
        }
        $book = self::bookByName($m[1]);
        if (! $book) {
            return null;
        }
        $chapter = (int) $m[2];
        $hasVerse = isset($m[3]) && $m[3] !== '';
        // Jude 3, Philemon 6: a book of one chapter is quoted by its verse.
        if (! $hasVerse && count($book['c']) === 1) {
            $m[3] = (string) $chapter;
            $hasVerse = true;
            $chapter = 1;
        }
        $verses = $book['c'][$chapter - 1] ?? null;
        if ($chapter < 1 || $verses === null) {
            return null;
        }

        $from = $hasVerse ? (int) $m[3] : 1;
        $to = isset($m[4]) && $m[4] !== '' ? (int) $m[4] : ($hasVerse ? $from : count($verses));
        if ($from < 1 || $to < $from || $to > count($verses) || ($to - $from + 1) > self::MAX_VERSES) {
            return null;
        }

        $name = $book['n'] === 'Psalms' ? 'Psalm' : $book['n'];
        $label = $hasVerse ? $name.' '.$chapter.':'.$from.($to > $from ? '-'.$to : '') : $name.' '.$chapter;
        if ($hasVerse && count($book['c']) === 1) {
            $label = $name.' '.$from.($to > $from ? '-'.$to : '');
        }

        return ['label' => $label, 'text' => implode(' ', array_slice($verses, $from - 1, $to - $from + 1))];
    }

    /**
     * Replaces every {{Reference}} the AI left with the verse. A reference that is not a real passage becomes plain "(Reference)",
     * so the preacher's pointer is not lost.
     *
     * @return array{text: string, added: int}
     */
    public static function expand(string $text): array
    {
        $added = 0;
        // A marker always stands as its own paragraph.
        $text = (string) preg_replace('/[ \t]*\{\{([^{}]{1,60})\}\}[ \t]*/u', "\n\n{{\$1}}\n\n", $text);
        $text = (string) preg_replace_callback('/^\{\{([^{}]+)\}\}$/mu', function ($m) use (&$added) {
            $found = self::lookup($m[1]);
            if (! $found) {
                return '('.trim($m[1]).')';
            }
            $added++;

            return '“'.$found['text'].'” — '.$found['label'].' (KJV)';
        }, $text);

        return ['text' => trim((string) preg_replace("/\n{3,}/", "\n\n", $text)), 'added' => $added];
    }

    /** The text with the AI's markers (passages and quotes) taken out, for counting what the speaker said. */
    public static function strip(string $text): string
    {
        return (string) preg_replace('/\{\{[^{}]*\}\}|<<<.*?>>>/us', '', $text);
    }
}
