<?php

namespace App\Support;

/**
 * Fills in Bible verses in text the author pasted: a {{John 1:16}} marker becomes the King James verse as a quote paragraph,
 * and a quote already written as > “words” — Reference (KJV) gets its words replaced with the exact King James text.
 */
class BookVerses
{
    /** @return array{text: string, filled: int, checked: int, missing: list<string>} */
    public static function fill(string $text): array
    {
        $filled = 0;
        $checked = 0;
        $missing = [];
        $text = str_replace(["\r\n", "\r"], "\n", $text);

        // Quotes that are already written out: keep the reference, take the words from our Bible.
        $text = (string) preg_replace_callback('/^>[ \t]*[“"].*[”"][ \t]*[—–-]+[ \t]*(.+?)[ \t]*\(KJV\)[ \t]*$/mu', function ($m) use (&$checked, &$missing) {
            $found = Bible::lookup($m[1]);
            if (! $found) {
                $missing[] = trim($m[1]);

                return $m[0];
            }
            $checked++;

            return self::quote($found);
        }, $text);

        // Markers: each stands as its own paragraph.
        $text = (string) preg_replace('/[ \t]*\{\{([^{}]{1,60})\}\}[ \t]*/u', "\n\n{{\$1}}\n\n", $text);
        $text = (string) preg_replace_callback('/^\{\{([^{}]+)\}\}$/mu', function ($m) use (&$filled, &$missing) {
            $found = Bible::lookup($m[1]);
            if (! $found) {
                $missing[] = trim($m[1]);

                return '('.trim($m[1]).')';
            }
            $filled++;

            return self::quote($found);
        }, $text);

        return [
            'text' => trim((string) preg_replace("/\n{3,}/", "\n\n", $text)),
            'filled' => $filled,
            'checked' => $checked,
            'missing' => array_values(array_unique($missing)),
        ];
    }

    /** @param array{label: string, text: string} $found */
    private static function quote(array $found): string
    {
        return '> “'.$found['text'].'” — '.$found['label'].' (KJV)';
    }
}
