<?php

namespace App\Support;

/**
 * Cuts a finished manuscript into chapters. The AI only says where chapters start; the author's own words are
 * cut at those places and never rewritten.
 */
class BookArrange
{
    /** The most paragraphs shown to the AI at once (the free plan limits how much text it takes per minute). */
    public const MAX_LINES = 250;

    /** @return list<string> */
    public static function paragraphs(string $text): array
    {
        $t = trim((string) preg_replace("/\r\n?/", "\n", str_replace("\u{00A0}", ' ', $text)));
        if ($t === '') {
            return [];
        }
        $parts = preg_split('/\n\s*\n/', $t) ?: [];
        if (count($parts) === 1) {
            $parts = preg_split('/\n+/', $t) ?: [];
        }

        $out = [];
        foreach ($parts as $p) {
            $p = trim((string) preg_replace('/\s*\n\s*/', ' ', $p));
            if ($p !== '') {
                $out[] = $p;
            }
        }

        return $out;
    }

    private static function wordCount(string $p): int
    {
        return count(preg_split('/\s+/u', trim($p), -1, PREG_SPLIT_NO_EMPTY) ?: []);
    }

    /** A short line with no full stop at the end reads like a title. */
    public static function looksLikeHeading(string $p): bool
    {
        return self::wordCount($p) <= 12 && ! preg_match('/[.,;:!?"\x{201D}\x{2019}]$/u', trim($p));
    }

    /**
     * What the AI is shown: paragraph number => its opening words. A long book shows only the short, title-like
     * paragraphs (plus the first one), so the request stays small.
     *
     * @param  list<string>  $paras
     * @return array<int, string>
     */
    public static function lines(array $paras): array
    {
        $open = fn (string $p, int $n): string => implode(' ', array_slice(preg_split('/\s+/u', trim($p), -1, PREG_SPLIT_NO_EMPTY) ?: [], 0, $n));
        $lines = [];
        if (count($paras) <= self::MAX_LINES) {
            foreach ($paras as $i => $p) {
                $lines[$i + 1] = $open($p, 10);
            }

            return $lines;
        }

        foreach ($paras as $i => $p) {
            if ($i === 0 || self::looksLikeHeading($p)) {
                $lines[$i + 1] = $open($p, 14);
            }
            if (count($lines) >= self::MAX_LINES) {
                break;
            }
        }

        return $lines;
    }

    /**
     * @param  list<string>  $paras
     * @param  list<array{start: int, title: string}>  $starts
     * @return list<array{title: string, body: string}>
     */
    public static function build(array $paras, array $starts): array
    {
        $n = count($paras);
        $titles = [];
        foreach ($starts as $s) {
            $at = (int) $s['start'];
            if ($at >= 1 && $at <= $n && ! isset($titles[$at])) {
                $titles[$at] = trim((string) $s['title']);
            }
        }
        ksort($titles);
        $at = array_keys($titles);
        if (count($at) < 2) {
            return [];
        }

        // If a chapter was marked on the line after its heading, take the heading with it.
        $moved = [];
        foreach ($at as $k => $from) {
            $prev = $at[$k - 1] ?? 0;
            if ($k > 0 && $from - 1 > $prev && self::looksLikeHeading($paras[$from - 2]) && ! self::looksLikeHeading($paras[$from - 1])) {
                $titles[$from - 1] = $titles[$from];
                unset($titles[$from]);
                $from--;
            }
            $moved[] = $from;
        }
        $at = $moved;

        $segments = [];
        if ($at[0] > 1) {
            $before = array_slice($paras, 0, $at[0] - 1);
            // A lone title line at the very top is the book's name, not a chapter.
            if (! (count($before) === 1 && self::looksLikeHeading($before[0]))) {
                $segments[] = ['title' => 'Introduction', 'paras' => $before];
            }
        }
        foreach ($at as $k => $from) {
            $to = ($at[$k + 1] ?? $n + 1) - 1;
            $segments[] = ['title' => $titles[$from], 'paras' => array_slice($paras, $from - 1, $to - $from + 1)];
        }

        $out = [];
        foreach ($segments as $seg) {
            $body = $seg['paras'];
            $title = $seg['title'];
            // The author already wrote a heading line: it becomes the title, in the author's own words.
            if (count($body) > 1 && self::looksLikeHeading($body[0])) {
                $title = trim((string) preg_replace('/^#+\s*/', '', array_shift($body)));
            }
            $text = implode("\n\n", $body);
            if (trim($text) === '') {
                continue;
            }
            $out[] = ['title' => mb_substr($title, 0, 160), 'body' => $text];
        }

        return count($out) >= 2 ? $out : [];
    }
}
