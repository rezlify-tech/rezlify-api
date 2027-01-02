<?php

namespace App\Services\Rezai;

/**
 * The parts of a page a person can move or remove by hand: what sits directly inside <main>, or inside <body>
 * apart from the header, menu and footer. As with VisualEdit, the page is never re-written by a parser.
 */
class Sections
{
    private const TOKENS = '~<!--.*?-->|<(script|style|textarea|template|svg|noscript)\b(?:[^>"\']|"[^"]*"|\'[^\']*\')*+(?<!/)>.*?</\1\s*>|<(/?)([a-zA-Z][a-zA-Z0-9-]*)(?:[^>"\']++|"[^"]*"|\'[^\']*\')*+>~si';

    private const VOID = ['area', 'base', 'br', 'col', 'embed', 'hr', 'img', 'input', 'link', 'meta', 'source', 'track', 'wbr'];

    /** @return list<array{start: int, length: int, label: string, id: string|null}> */
    public static function of(string $html): array
    {
        if (! preg_match_all(self::TOKENS, $html, $found, PREG_OFFSET_CAPTURE | PREG_SET_ORDER)) {
            return [];
        }
        $inside = preg_match('~<main\b~i', $html) ? 'main' : 'body';
        $depth = null;
        $open = null;
        $sections = [];
        foreach ($found as $token) {
            [$tag, $at] = $token[0];
            $name = strtolower($token[3][0] ?? '');
            if ($name === '') {
                continue;
            }
            $closing = ($token[2][0] ?? '') === '/';
            if ($depth === null) {
                if (! $closing && $name === $inside) {
                    $depth = 0;
                }

                continue;
            }
            if ($closing) {
                if ($depth === 0) {
                    break;
                }
                if (--$depth === 0 && $open !== null) {
                    $sections[] = self::section($html, $open[0], $at + strlen($tag) - $open[0], $open[1]);
                    $open = null;
                }

                continue;
            }
            $empty = in_array($name, self::VOID, true) || str_ends_with($tag, '/>');
            if ($depth === 0 && ! $empty && in_array($name, ['section', 'div', 'article', 'aside'], true)) {
                $open = [$at, $tag];
            }
            if (! $empty) {
                $depth++;
            }
        }

        return $sections;
    }

    /** Puts section $a where $b is and the other way round; whatever lies between stays. */
    public static function swap(string $html, int $a, int $b): string
    {
        $all = self::of($html);
        [$first, $second] = [$all[$a], $all[$b]];
        $one = substr($html, $first['start'], $first['length']);
        $two = substr($html, $second['start'], $second['length']);

        return substr_replace(substr_replace($html, $one, $second['start'], $second['length']), $two, $first['start'], $first['length']);
    }

    public static function remove(string $html, int $n): string
    {
        $section = self::of($html)[$n];

        return substr_replace($html, '', $section['start'], $section['length']);
    }

    /** Takes out links to a removed section: "#id" on its own page, "page.html#id" anywhere. */
    public static function unlink(string $html, string $id, string $page, bool $samePage): string
    {
        $target = preg_quote($page, '~').'#'.preg_quote($id, '~');
        if ($samePage) {
            $target = '(?:'.$target.'|#'.preg_quote($id, '~').')';
        }
        $link = '<a\b[^>]*\shref=(["\'])(?:\./)?'.$target.'\1[^>]*>(?:(?!</a>).)*</a>';

        $html = (string) preg_replace('~<li\b[^>]*>\s*'.$link.'\s*</li>~si', '', $html);

        return (string) preg_replace('~'.$link.'~si', '', $html);
    }

    /** @return array{start: int, length: int, label: string, id: string|null} */
    private static function section(string $html, int $start, int $length, string $tag): array
    {
        $inner = substr($html, $start, $length);
        $label = preg_match('~<h[1-4]\b[^>]*>(.*?)</h[1-4]>~si', $inner, $m) ? VisualEdit::plain(strip_tags(str_replace('<br', ' <br', $m[1]))) : '';
        if ($label === '') {
            $label = VisualEdit::plain(strip_tags((string) preg_replace('~<(script|style|svg)\b.*?</\1\s*>~si', '', str_replace('<', ' <', $inner))));
        }
        $id = preg_match('~\sid=(["\'])([A-Za-z][\w-]*)\1~', $tag, $m) ? $m[2] : null;

        return ['start' => $start, 'length' => $length, 'label' => mb_strimwidth($label === '' ? 'Pictures' : $label, 0, 60, '…'), 'id' => $id];
    }
}
