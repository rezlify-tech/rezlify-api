<?php

namespace App\Support;

/** Spoken text arrives as one long run of sentences. This groups them into paragraphs a few sentences long. */
class Paragraphs
{
    public static function from(string $text, int $sentences = 4, int $maxChars = 650): string
    {
        $text = trim((string) preg_replace('/\s+/u', ' ', $text));
        if ($text === '') {
            return '';
        }

        $parts = preg_split('/(?<=[.!?])\s+(?=["“\'‘(]?\p{Lu})/u', $text) ?: [$text];

        $out = [];
        $cur = [];
        $len = 0;
        foreach ($parts as $sentence) {
            $cur[] = $sentence;
            $len += mb_strlen($sentence);
            if (count($cur) >= $sentences || $len >= $maxChars) {
                $out[] = implode(' ', $cur);
                $cur = [];
                $len = 0;
            }
        }
        if ($cur !== []) {
            $out[] = implode(' ', $cur);
        }

        return implode("\n\n", $out);
    }
}
