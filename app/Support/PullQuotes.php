<?php

namespace App\Support;

/**
 * The lines the AI marked as worth quoting, as <<<…>>>. A line is kept only if it really is in the text, word for word,
 * so the AI can never invent a quote. A kept line is set as its own paragraph, starting with "> ", after the paragraph it came from.
 */
class PullQuotes
{
    public const MAX_PER_PIECE = 2;

    /** @return array{text: string, added: int} */
    public static function apply(string $tidied): array
    {
        preg_match_all('/<<<(.*?)>>>/us', $tidied, $m);
        $plain = trim((string) preg_replace("/\n{3,}/", "\n\n", (string) preg_replace('/[ \t]*<<<.*?>>>[ \t]*/us', '', $tidied)));
        $paragraphs = preg_split('/\n\s*\n/u', $plain) ?: [];
        $insert = [];

        foreach ($m[1] as $raw) {
            if (count($insert) >= self::MAX_PER_PIECE) {
                break;
            }
            $want = trim((string) preg_replace('/\s+/u', ' ', $raw), " \t\n\r\"“”");
            $words = SpokenCleanup::wordCount($want);
            if ($words < 5 || $words > 45 || str_contains($want, '[[') || str_contains($want, '{{')) {
                continue;
            }
            foreach ($paragraphs as $i => $p) {
                if (isset($insert[$i]) || str_starts_with(trim($p), '{{') || str_starts_with(trim($p), '> ')) {
                    continue;
                }
                $flat = (string) preg_replace('/\s+/u', ' ', $p);
                $at = mb_stripos($flat, $want);
                if ($at !== false) {
                    $insert[$i] = mb_substr($flat, $at, mb_strlen($want));
                    break;
                }
            }
        }

        $out = [];
        foreach ($paragraphs as $i => $p) {
            $out[] = $p;
            if (isset($insert[$i])) {
                $out[] = '> '.$insert[$i];
            }
        }

        return ['text' => implode("\n\n", $out), 'added' => count($insert)];
    }
}
