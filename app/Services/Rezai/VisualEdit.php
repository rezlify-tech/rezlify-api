<?php

namespace App\Services\Rezai;

/**
 * Click to edit: a person changes a word or a picture on their own website, without the AI and without using a build.
 * The page is never re-written by a parser: only the exact piece they picked is replaced.
 */
class VisualEdit
{
    /** Tags, comments and the blocks whose insides are never words on the page. What lies between is text. */
    private const MARKUP = '~<!--.*?-->|<(script|style|textarea|title|svg|template|noscript)\b(?:[^>"\']|"[^"]*"|\'[^\']*\')*+(?<!/)>.*?</\1\s*>|</?[a-zA-Z](?:[^>"\']++|"[^"]*"|\'[^\']*\')*+>|<![^>]*+>~si';

    /**
     * @return array{text: list<array{int, int}>, img: list<array{int, int}>, source: list<array{int, int, int}>}
     *                                                                                                          where each piece of text and each picture starts, and how long it is
     */
    private static function parts(string $html): array
    {
        if (preg_match_all(self::MARKUP, $html, $found, PREG_OFFSET_CAPTURE) === false) {
            throw new RezaiProblem('This page cannot be edited by hand. Ask for the change in the chat.');
        }
        $parts = ['text' => [], 'img' => [], 'source' => []];
        $body = false;
        $at = 0;
        $picture = 0;
        foreach ($found[0] as [$tag, $start]) {
            if ($body && $start > $at && self::plain(substr($html, $at, $start - $at)) !== '') {
                $parts['text'][] = [$at, $start - $at];
            }
            $at = $start + strlen($tag);
            if (preg_match('~^<body\b~i', $tag)) {
                $body = true;
            } elseif (preg_match('~^<picture\b~i', $tag)) {
                $picture++;
            } elseif (preg_match('~^<source\b~i', $tag)) {
                $parts['source'][] = [$start, strlen($tag), $picture];
            } elseif ($body && preg_match('~^<img\b~i', $tag)) {
                $parts['img'][] = [$start, strlen($tag), $picture];
            }
        }

        return $parts;
    }

    /** Words as a person reads them. */
    public static function plain(string $text): string
    {
        return trim((string) preg_replace('/[\s\x{00A0}]+/u', ' ', html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8')));
    }

    /** The page as shown while editing: every piece of text and picture is numbered, and taps are reported. */
    public static function mark(string $html): string
    {
        $parts = self::parts($html);
        $marks = [];
        foreach ($parts['text'] as $n => [$start]) {
            $marks[$start] = "<!--rzt:{$n}-->";
        }
        foreach ($parts['img'] as $n => [$start]) {
            // Just after "<img".
            $marks[$start + 4] = " data-rz-img=\"{$n}\"";
        }
        // Every element is numbered too, for changing how it looks.
        foreach (Design::marks($html) as $at => $mark) {
            $marks[$at] = $mark.($marks[$at] ?? '');
        }
        krsort($marks);
        foreach ($marks as $at => $mark) {
            $html = substr_replace($html, $mark, $at, 0);
        }
        $script = '<script>'.file_get_contents(resource_path('rezai/edit.js')).'</script>';
        $end = strripos($html, '</body>');

        return $end === false ? $html.$script : substr_replace($html, $script, $end, 0);
    }

    /** Changes piece number $n, if it still says $was. Null when it does not. */
    public static function text(string $html, int $n, string $was, string $now): ?string
    {
        [$start, $length] = self::parts($html)['text'][$n] ?? [null, null];
        if ($start === null) {
            return null;
        }
        $old = substr($html, $start, $length);

        return self::plain($old) === self::plain($was) ? substr_replace($html, self::words($old, $now), $start, $length) : null;
    }

    /** The same words wherever else they appear on a page, such as a phone number in the footer. */
    public static function everyText(string $html, string $was, string $now): string
    {
        foreach (array_reverse(self::parts($html)['text']) as [$start, $length]) {
            $old = substr($html, $start, $length);
            if (self::plain($old) === self::plain($was)) {
                $html = substr_replace($html, self::words($old, $now), $start, $length);
            }
        }

        return $html;
    }

    /** Puts another picture in place of number $n, if that one still shows $was. */
    public static function image(string $html, int $n, string $was, string $src): ?string
    {
        $parts = self::parts($html);
        if (! isset($parts['img'][$n]) || self::src(substr($html, ...array_slice($parts['img'][$n], 0, 2))) !== $was) {
            return null;
        }
        [$start, $length, $picture] = $parts['img'][$n];
        $changes = [$start => [$length, self::swap(substr($html, $start, $length), $src)]];
        // Inside <picture>, the other sizes would win over the new one.
        foreach ($parts['source'] as [$at, $long, $in]) {
            if ($picture && $in === $picture) {
                $changes[$at] = [$long, ''];
            }
        }
        krsort($changes);
        foreach ($changes as $at => [$long, $new]) {
            $html = substr_replace($html, $new, $at, $long);
        }

        return $html;
    }

    public static function everyImage(string $html, string $was, string $src): string
    {
        foreach (array_reverse(self::parts($html)['img']) as [$start, $length]) {
            $tag = substr($html, $start, $length);
            if (self::src($tag) === $was) {
                $html = substr_replace($html, self::swap($tag, $src), $start, $length);
            }
        }

        return $html;
    }

    private static function words(string $old, string $now): string
    {
        preg_match('/^(\s*).*?(\s*)$/s', $old, $space);

        return ($space[1] ?? '').htmlspecialchars(self::plain(htmlspecialchars($now, ENT_NOQUOTES, 'UTF-8')), ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8').($space[2] ?? '');
    }

    private static function src(string $tag): ?string
    {
        if (! preg_match('~\ssrc\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s>]+))~i', $tag, $m)) {
            return null;
        }

        // Whichever of the three ways it was quoted.
        return html_entity_decode(implode('', array_slice($m, 1)), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    private static function swap(string $tag, string $src): string
    {
        $tag = preg_replace('~\s(?:srcset|sizes)\s*=\s*(?:"[^"]*"|\'[^\']*\'|[^\s>]+)~i', '', $tag);

        return preg_replace_callback('~\ssrc\s*=\s*(?:"[^"]*"|\'[^\']*\'|[^\s>]+)~i', fn () => ' src="'.htmlspecialchars($src).'"', $tag, 1);
    }
}
