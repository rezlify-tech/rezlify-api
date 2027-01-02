<?php

namespace App\Services\Rezai;

use Illuminate\Support\Facades\File;

/**
 * Changing how a part of a page looks, without the AI. Only the opening tag of the chosen element is rewritten:
 * as with VisualEdit, the page is never re-written by a parser.
 */
class Design
{
    public const SETTINGS = ['color', 'background', 'size', 'weight', 'italic', 'align', 'font', 'radius', 'space', 'height', 'focus', 'dark', 'photo'];

    public const FONTS = [
        'sans' => 'system-ui, -apple-system, "Segoe UI", Roboto, sans-serif',
        'serif' => 'Georgia, "Times New Roman", serif',
        'rounded' => 'ui-rounded, "SF Pro Rounded", Nunito, system-ui, sans-serif',
        'mono' => 'ui-monospace, Menlo, Consolas, monospace',
    ];

    private const TOKENS = '~<!--.*?-->|<(script|style|textarea|template|svg|noscript|title)\b(?:[^>"\']|"[^"]*"|\'[^\']*\')*+(?<!/)>.*?</\1\s*>|<(/?)([a-zA-Z][a-zA-Z0-9-]*)(?:[^>"\']++|"[^"]*"|\'[^\']*\')*+>~si';

    private const STEPS_KEPT = 20;

    /** @return list<array{start: int, length: int, name: string}> the elements inside <body>, in order */
    public static function elements(string $html): array
    {
        preg_match_all(self::TOKENS, $html, $found, PREG_OFFSET_CAPTURE | PREG_SET_ORDER);
        $body = false;
        $all = [];
        foreach ($found as $token) {
            $name = strtolower($token[3][0] ?? '');
            if ($name === '' || ($token[2][0] ?? '') === '/') {
                continue;
            }
            if ($name === 'body') {
                $body = true;
            } elseif ($body && ! in_array($name, ['br', 'wbr', 'source', 'picture'], true)) {
                $all[] = ['start' => $token[0][1], 'length' => strlen($token[0][0]), 'name' => $name];
            }
        }

        return $all;
    }

    /** @return list<string> how each element is known to the edit view, so a second change can follow without a reload */
    public static function keys(string $html): array
    {
        return array_map(fn (array $e) => hash('crc32b', substr($html, $e['start'], $e['length'])), self::elements($html));
    }

    /** @return array<int, string> what the edit view adds, and where */
    public static function marks(string $html): array
    {
        $sections = array_flip(array_column(Sections::of($html), 'start'));
        $marks = [];
        foreach (self::elements($html) as $n => $e) {
            $key = hash('crc32b', substr($html, $e['start'], $e['length']));
            $marks[$e['start'] + 1 + strlen($e['name'])] = " data-rz-el=\"{$n}:{$key}\"".(isset($sections[$e['start']]) ? ' data-rz-sec' : '');
        }

        return $marks;
    }

    /** @return array{start: int, tag: string, name: string, class: string} element number $n, if it is still the one tapped */
    public static function at(string $html, int $n, string $key): array
    {
        $e = self::elements($html)[$n] ?? null;
        $tag = $e ? substr($html, $e['start'], $e['length']) : '';
        if ($e === null || hash('crc32b', $tag) !== $key) {
            throw new RezaiProblem('The page has changed since you tapped it. Tap it again.');
        }

        return ['start' => $e['start'], 'tag' => $tag, 'name' => $e['name'], 'class' => (string) self::attribute($tag, 'class')];
    }

    /** @param  array<string, mixed>  $set  what was picked @return array<string, string> the CSS it means */
    public static function css(array $set, string $tag): array
    {
        $css = [];
        if (isset($set['color'])) {
            $css['color'] = strtolower($set['color']);
        }
        if (isset($set['background'])) {
            $css['background-color'] = strtolower($set['background']);
            $css['background-image'] = 'none';
        }
        if (isset($set['size'])) {
            $css['font-size'] = (int) $set['size'].'px';
            $css['line-height'] = (int) $set['size'] >= 24 ? '1.2' : '1.5';
        }
        if (isset($set['weight'])) {
            $css['font-weight'] = (string) (int) $set['weight'];
        }
        if (isset($set['italic'])) {
            $css['font-style'] = $set['italic'] ? 'italic' : 'normal';
        }
        if (isset($set['align'])) {
            $css['text-align'] = $set['align'];
        }
        if (isset($set['font'])) {
            $css['font-family'] = self::FONTS[$set['font']];
        }
        if (isset($set['radius'])) {
            $css['border-radius'] = (int) $set['radius'].'px';
        }
        if (isset($set['space'])) {
            $css['padding-top'] = $css['padding-bottom'] = (int) $set['space'].'px';
        }
        if (isset($set['height'])) {
            $css['height'] = $set['height'] === 'auto' ? 'auto' : (int) $set['height'].'px';
            $css['object-fit'] = 'cover';
        }
        if (isset($set['focus'])) {
            $css['object-position'] = $set['focus'];
        }
        if (isset($set['photo']) || isset($set['dark'])) {
            // The picture already behind it, when only the darkness changes.
            $now = self::declarations((string) self::attribute($tag, 'style'))['background-image'] ?? '';
            $url = $set['photo'] ?? (preg_match('~url\("([^"]+)"\)~', $now, $m) ? $m[1] : null);
            if ($url === null) {
                throw new RezaiProblem('Add a background picture first.');
            }
            $dark = isset($set['dark']) ? (int) $set['dark'] : (preg_match('~rgba\(0, 0, 0, ([\d.]+)\)~', $now, $d) ? (int) round($d[1] * 100) : 45);
            $shade = 'rgba(0, 0, 0, '.($dark / 100).')';
            $css['background-image'] = "linear-gradient({$shade}, {$shade}), url(\"{$url}\")";
            $css['background-size'] = 'cover';
            $css['background-position'] = 'center';
        }

        return $css;
    }

    /** @param  array<string, mixed>  $change  css, href, alt, hidden or reset */
    public static function apply(string $html, int $n, array $change): string
    {
        $e = self::elements($html)[$n];
        $html = substr_replace($html, self::rewrite(substr($html, $e['start'], $e['length']), $e['name'], $change), $e['start'], $e['length']);

        return ($change['hidden'] ?? false) ? self::withHiding($html) : $html;
    }

    /** The same change on every element of the same kind and class. */
    public static function applyAlike(string $html, array $like, array $change): string
    {
        foreach (array_reverse(self::elements($html), true) as $n => $e) {
            if ($e['name'] === $like['name'] && (string) self::attribute(substr($html, $e['start'], $e['length']), 'class') === $like['class']) {
                $html = self::apply($html, $n, $change);
            }
        }

        return $html;
    }

    public static function duplicate(string $html, int $start, int $length): string
    {
        // Two parts must not answer to one id.
        $copy = (string) preg_replace('~(<[a-zA-Z][^>]*?)\sid\s*=\s*(?:"[^"]*"|\'[^\']*\')~', '$1', substr($html, $start, $length));

        return substr_replace($html, "\n".$copy, $start + $length, 0);
    }

    /** Gives section number $n an id for a button to jump to, if it has none. */
    public static function anchor(string $html, int $n): string
    {
        $section = Sections::of($html)[$n] ?? null;
        if ($section === null || $section['id'] !== null || ! preg_match('~^<[a-zA-Z][a-zA-Z0-9-]*~', substr($html, $section['start'], 40), $m)) {
            return $html;
        }

        return substr_replace($html, ' id="part-'.($n + 1).'"', $section['start'] + strlen($m[0]), 0);
    }

    /** Keeps the pages as they are now, before a change. */
    public static function remember(string $folder): void
    {
        $steps = glob($folder.'.undo/*', GLOB_ONLYDIR) ?: [];
        natsort($steps);
        $steps = array_values($steps);
        $next = $steps === [] ? 1 : (int) basename(end($steps)) + 1;
        while (count($steps) >= self::STEPS_KEPT) {
            File::deleteDirectory(array_shift($steps));
        }
        File::ensureDirectoryExists($folder.'.undo/'.$next, 0755);
        foreach (File::allFiles($folder) as $file) {
            if (in_array(strtolower($file->getExtension()), ['html', 'css'], true)) {
                $to = $folder.'.undo/'.$next.'/'.$file->getRelativePathname();
                File::ensureDirectoryExists(dirname($to), 0755);
                File::copy($file->getPathname(), $to);
            }
        }
    }

    public static function restore(string $folder): void
    {
        $steps = glob($folder.'.undo/*', GLOB_ONLYDIR) ?: [];
        natsort($steps);
        $last = end($steps);
        if ($last !== false) {
            File::copyDirectory($last, $folder);
            File::deleteDirectory($last);
        }
    }

    private static function withHiding(string $html): string
    {
        if (str_contains($html, '<style data-rz-hide>')) {
            return $html;
        }
        $style = '<style data-rz-hide>[data-rz-hidden]{display:none!important}</style>';
        $head = stripos($html, '</head>');

        return $head === false ? $style.$html : substr_replace($html, $style, $head, 0);
    }

    private static function rewrite(string $tag, string $name, array $change): string
    {
        if ($change['reset'] ?? false) {
            $was = self::attribute($tag, 'data-rz-was');
            if ($was !== null) {
                $tag = self::set(self::set($tag, 'style', $was === '' ? null : $was), 'data-rz-was', null);
            }

            return self::set($tag, 'data-rz-hidden', null);
        }
        if (isset($change['css'])) {
            $style = (string) self::attribute($tag, 'style');
            if (self::attribute($tag, 'data-rz-was') === null) {
                $tag = self::set($tag, 'data-rz-was', $style);
            }
            $all = self::declarations($style);
            foreach ($change['css'] as $property => $value) {
                unset($all[$property]);
                $all[$property] = $value.' !important';
            }
            $tag = self::set($tag, 'style', implode('; ', array_map(fn ($p, $v) => "{$p}: {$v}", array_keys($all), $all)));
        }
        if (isset($change['href'])) {
            if ($name !== 'a') {
                throw new RezaiProblem('This button sends a form, so it cannot be pointed somewhere else.');
            }
            $out = str_starts_with($change['href'], 'http');
            $tag = self::set(self::set(self::set($tag, 'href', $change['href']), 'target', $out ? '_blank' : null), 'rel', $out ? 'noopener' : null);
        }
        if (array_key_exists('alt', $change)) {
            $tag = self::set($tag, 'alt', $change['alt']);
        }
        if (array_key_exists('hidden', $change)) {
            $tag = self::set($tag, 'data-rz-hidden', $change['hidden'] ? '1' : null);
        }

        return $tag;
    }

    /** @return array<string, string> property to value, as written (a value may keep its "!important") */
    private static function declarations(string $style): array
    {
        $parts = [];
        $part = '';
        $depth = 0;
        $quote = null;
        foreach (mb_str_split($style) as $c) {
            if ($quote !== null) {
                $quote = $c === $quote ? null : $quote;
            } elseif ($c === '"' || $c === "'") {
                $quote = $c;
            } elseif ($c === '(') {
                $depth++;
            } elseif ($c === ')') {
                $depth--;
            } elseif ($c === ';' && $depth <= 0) {
                $parts[] = $part;
                $part = '';

                continue;
            }
            $part .= $c;
        }
        $all = [];
        foreach ([...$parts, $part] as $one) {
            [$property, $value] = array_pad(explode(':', $one, 2), 2, '');
            if (trim($property) !== '' && trim($value) !== '') {
                $all[strtolower(trim($property))] = trim($value);
            }
        }

        return $all;
    }

    /** Matches one attribute of an opening tag, stepping over the others so that text inside them is never mistaken for it. */
    private static function find(string $tag, string $name): ?array
    {
        preg_match_all('~\s+([^\s=/>"\']+)(?:\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s>"\']+)))?~', $tag, $all, PREG_OFFSET_CAPTURE | PREG_SET_ORDER);
        foreach ($all as $m) {
            if (strcasecmp($m[1][0], $name) === 0) {
                $value = ($m[2][0] ?? '').($m[3][0] ?? '').($m[4][0] ?? '');

                return [$m[0][1], strlen($m[0][0]), html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8')];
            }
        }

        return null;
    }

    private static function attribute(string $tag, string $name): ?string
    {
        return self::find($tag, $name)[2] ?? null;
    }

    private static function set(string $tag, string $name, ?string $value): string
    {
        $new = $value === null ? '' : ' '.$name.'="'.htmlspecialchars($value, ENT_COMPAT | ENT_SUBSTITUTE, 'UTF-8').'"';
        if ($found = self::find($tag, $name)) {
            return substr_replace($tag, $new, $found[0], $found[1]);
        }
        if ($value === null) {
            return $tag;
        }

        return substr_replace($tag, $new, str_ends_with($tag, '/>') ? -2 : -1, 0);
    }
}
