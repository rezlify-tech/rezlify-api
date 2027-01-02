<?php

namespace App\Services\Rezai;

use Illuminate\Support\Facades\File;

/**
 * The whole website's colours, lettering, corners and spacing, changed in one place with no AI. It works on the
 * stylesheet as the builder wrote it, so it needs nothing special from older websites.
 */
class Theme
{
    public const THEMES = [
        'clean' => ['name' => 'Clean', 'paper' => '#ffffff', 'ink' => '#16181b', 'accent' => '#2f62ea', 'on' => '#ffffff'],
        'forest' => ['name' => 'Forest', 'paper' => '#f6f7f4', 'ink' => '#17231d', 'accent' => '#0a7a55', 'on' => '#ffffff'],
        'clay' => ['name' => 'Clay', 'paper' => '#fbf6f2', 'ink' => '#2a1e19', 'accent' => '#b4532a', 'on' => '#ffffff'],
        'plum' => ['name' => 'Plum', 'paper' => '#fbf9fd', 'ink' => '#1f1630', 'accent' => '#5b3fd1', 'on' => '#ffffff'],
        'rose' => ['name' => 'Rose', 'paper' => '#fff8f8', 'ink' => '#2b1720', 'accent' => '#c2255c', 'on' => '#ffffff'],
        'navy' => ['name' => 'Navy', 'paper' => '#f7f8fb', 'ink' => '#0f1c36', 'accent' => '#1f4fa8', 'on' => '#ffffff'],
        'night' => ['name' => 'Night', 'paper' => '#101214', 'ink' => '#f2f3f4', 'accent' => '#5eead4', 'on' => '#06231e'],
    ];

    /** Headings, then everything else. */
    public const FONTS = [
        'modern' => ['name' => 'Modern', 'head' => 'Manrope', 'body' => 'Manrope'],
        'classic' => ['name' => 'Classic', 'head' => 'Playfair Display', 'body' => 'Source Sans 3'],
        'editorial' => ['name' => 'Editorial', 'head' => 'Fraunces', 'body' => 'Inter'],
        'friendly' => ['name' => 'Friendly', 'head' => 'Nunito', 'body' => 'Nunito'],
        'bold' => ['name' => 'Bold', 'head' => 'Archivo Black', 'body' => 'Archivo'],
        'tech' => ['name' => 'Tech', 'head' => 'Space Grotesk', 'body' => 'Inter'],
    ];

    public const CORNERS = ['sharp' => [0, 0], 'soft' => [8, 8], 'round' => [20, 999]];

    public const SPACING = ['tight' => 36, 'normal' => null, 'roomy' => 112];

    private const COLOUR = '~url\([^)]*\)(*SKIP)(*FAIL)|#(?:[0-9a-f]{8}|[0-9a-f]{6}|[0-9a-f]{4}|[0-9a-f]{3})(?![\w-])|rgba?\(\s*\d+[\s,]+\d+[\s,]+\d+(?:\s*[,/]\s*[\d.]+%?)?\s*\)|(?<![\w-])(?:white|black)(?![\w-])~i';

    private const DECLARATION = '~(?<=[{;])(\s*)(-{0,2}[a-z_][\w-]*)(\s*:\s*)([^;{}]+)(?=[;}])~i';

    /** Properties left alone: their words are not colours. */
    private const LEAVE = '~font|content|grid|animation|transition~i';

    /** The colours the website is made of, the most used first. */
    public static function colours(string $folder): array
    {
        $uses = [];
        foreach (self::sheets($folder) as $css) {
            self::declarations($css, function (string $property, string $value) use (&$uses) {
                foreach (self::found($value) as [$hex]) {
                    $uses[$hex] = ($uses[$hex] ?? 0) + 1;
                }

                return null;
            });
        }
        arsort($uses);

        return array_slice(array_map(fn (string $hex, int $n) => ['hex' => $hex, 'uses' => $n], array_keys($uses), $uses), 0, 6);
    }

    /**
     * What each ready-made choice would make of the website as it is now, worked out on a copy.
     *
     * @return array<string, array{files: array<string, string>, blocks: list<string>}> keyed "action:value"
     */
    public static function looks(string $folder, string $page): array
    {
        $choices = [
            'theme' => array_keys(self::THEMES), 'font' => array_keys(self::FONTS),
            'corners' => array_keys(self::CORNERS), 'spacing' => array_keys(self::SPACING),
        ];
        $copy = sys_get_temp_dir().'/rz-look-'.bin2hex(random_bytes(8));
        $looks = [];
        try {
            foreach ($choices as $action => $values) {
                foreach ($values as $value) {
                    File::deleteDirectory($copy);
                    foreach (File::allFiles($folder) as $file) {
                        if (in_array(strtolower($file->getExtension()), ['html', 'css'], true)) {
                            File::ensureDirectoryExists(dirname($copy.'/'.$file->getRelativePathname()));
                            File::copy($file->getPathname(), $copy.'/'.$file->getRelativePathname());
                        }
                    }
                    try {
                        match ($action) {
                            'theme' => self::theme($copy, $value),
                            'font' => self::fonts($copy, $value),
                            'corners' => self::corners($copy, $value),
                            'spacing' => self::spacing($copy, $value),
                        };
                    } catch (RezaiProblem) {
                        continue;
                    }
                    $files = [];
                    foreach (File::allFiles($copy) as $file) {
                        if (strtolower($file->getExtension()) === 'css') {
                            $files[str_replace('\\', '/', $file->getRelativePathname())] = File::get($file->getPathname());
                        }
                    }
                    preg_match_all('~<style(?![^>]*data-rz)[^>]*>(.*?)</style>~is', File::get($copy.'/'.$page), $blocks);
                    $looks[$action.':'.$value] = ['files' => $files, 'blocks' => $blocks[1]];
                }
            }
        } finally {
            File::deleteDirectory($copy);
        }

        return $looks;
    }

    /** One colour becomes another everywhere. */
    public static function recolour(string $folder, string $from, string $to): void
    {
        $from = strtolower($from);
        $to = strtolower($to);
        $changed = 0;
        $swap = function (array $m) use ($from, $to, &$changed) {
            [$hex, $alpha] = self::read($m[0]);
            if ($hex !== $from) {
                return $m[0];
            }
            $changed++;

            return self::write($to, $alpha);
        };
        self::rewrite($folder, fn (string $css) => self::declarations($css, fn (string $property, string $value) => preg_replace_callback(self::COLOUR, $swap, $value)));
        if (! $changed) {
            throw new RezaiProblem('That colour is no longer on the website.');
        }
    }

    /**
     * A ready-made set of colours. Greys keep their place between the text and the page, by how light they were;
     * the website's own strong colour becomes the theme's, with its lighter and darker shades.
     */
    public static function theme(string $folder, string $id): void
    {
        $theme = self::THEMES[$id];
        $all = implode("\n", self::sheets($folder));
        $vars = [];
        preg_match_all('~(--[\w-]+)\s*:\s*([^;{}]+)~', $all, $found, PREG_SET_ORDER);
        foreach ($found as [, $name, $value]) {
            $vars[$name] = trim($value);
        }
        $resolve = function (string $value) use ($vars): string {
            for ($i = 0; $i < 2; $i++) {
                $value = (string) preg_replace_callback('~var\(\s*(--[\w-]+)[^()]*\)~', fn ($m) => $vars[$m[1]] ?? '', $value);
            }

            return $value;
        };

        $greys = [];
        $strong = [];
        self::declarations($all, function (string $property, string $value) use (&$greys, &$strong) {
            foreach (self::found($value) as [$hex, $alpha]) {
                if (self::isStrong($hex)) {
                    $strong[$hex] = ($strong[$hex] ?? 0) + 1;
                } elseif ($alpha >= 1) {
                    $greys[] = self::light($hex);
                }
            }

            return null;
        });
        arsort($strong);
        $main = array_key_first($strong);
        // Is the page itself dark now?
        $dark = false;
        if (preg_match('~(?:^|[}\s,])body\b[^{}]*\{([^{}]*)\}~i', $all, $body) && preg_match('~(?<![\w-])background(?:-color)?\s*:\s*([^;]+)~i', $body[1], $bg)) {
            $first = self::found($resolve($bg[1]))[0] ?? null;
            $dark = $first !== null && self::light($first[0]) < 0.4;
        }
        $low = $greys === [] ? 0.0 : min($greys);
        $high = $greys === [] ? 1.0 : max($greys);
        if ($high - $low < 0.2) {
            [$low, $high] = [0.0, 1.0];
        }

        $new = function (string $hex, float $alpha) use ($theme, $main, $low, $high, $dark): ?string {
            if (self::isStrong($hex)) {
                $step = self::light($hex) - self::light((string) $main);
                $shade = abs($step) < 0.06 ? $theme['accent'] : self::mix($theme['accent'], $step > 0 ? '#ffffff' : '#000000', min(0.85, abs($step) * 1.4));

                return self::write($shade, $alpha);
            }
            // Veils over pictures stay as they are.
            if ($alpha < 1) {
                return null;
            }
            $t = max(0.0, min(1.0, (self::light($hex) - $low) / ($high - $low)));

            return self::mix($theme['ink'], $theme['paper'], $dark ? 1 - $t : $t);
        };

        self::rewrite($folder, fn (string $css) => (string) preg_replace_callback('~\{([^{}]*)\}~', function (array $block) use ($new, $resolve, $theme) {
            $inside = $block[1];
            // Words on a strong colour take the theme's colour for that.
            $onStrong = false;
            // Words over a picture or a veil keep their own colour: the picture does not change with the theme.
            $overPicture = (bool) preg_match('~(?<![\w-])background(?:-image)?\s*:[^;]*(url\(|gradient\()~i', $inside);
            if (preg_match_all('~(?<![\w-])background(?:-color)?\s*:\s*([^;]+)~i', $inside, $backs)) {
                $first = self::found($resolve(end($backs[1])))[0] ?? null;
                $onStrong = $first !== null && $first[1] >= 1 && self::isStrong($first[0]);
            }

            return self::declarations('{'.$inside.';}', function (string $property, string $value) use ($new, $onStrong, $overPicture, $theme) {
                if ($overPicture && strtolower($property) === 'color') {
                    return null;
                }
                if ($onStrong && strtolower($property) === 'color') {
                    return $theme['on'].(stripos($value, '!important') === false ? '' : ' !important');
                }

                return preg_replace_callback(self::COLOUR, function (array $m) use ($new) {
                    [$hex, $alpha] = self::read($m[0]);

                    return $hex === null ? $m[0] : ($new($hex, $alpha) ?? $m[0]);
                }, $value);
            }, true);
        }, $css));
    }

    public static function fonts(string $folder, string $id): void
    {
        $font = self::FONTS[$id];
        $families = array_unique([$font['head'], $font['body']]);
        $query = implode('&', array_map(fn (string $f) => 'family='.str_replace(' ', '+', $f).($f === 'Archivo Black' ? '' : ':wght@400;600;700'), $families));
        $head = '"'.$font['head'].'", system-ui, sans-serif';
        $body = '"'.$font['body'].'", system-ui, sans-serif';
        self::mark($folder, 'fonts',
            "@import url('https://fonts.googleapis.com/css2?{$query}&display=swap');",
            "body, p, li, a, button, input, textarea, select, label, td, th, blockquote, figcaption { font-family: {$body} !important; }\n"
            ."h1, h2, h3, h4, h5, h6 { font-family: {$head} !important; }\n"
            ."h1 *, h2 *, h3 *, h4 *, h5 *, h6 * { font-family: inherit !important; }");
    }

    public static function corners(string $folder, string $id): void
    {
        [$box, $button] = self::CORNERS[$id];
        // Circles stay circles.
        self::rewrite($folder, fn (string $css) => self::declarations($css, fn (string $property, string $value) => preg_match('~^border(-\w+){0,2}-radius$~i', $property) && ! str_contains($value, '50%') && trim($value) !== '0'
            ? $box.'px'.(stripos($value, '!important') === false ? '' : ' !important')
            : null));
        self::mark($folder, 'corners', null, "img, input, textarea, select { border-radius: {$box}px !important; }\nbutton, [class*=\"btn\"], [class*=\"button\"] { border-radius: {$button}px !important; }");
    }

    public static function spacing(string $folder, string $id): void
    {
        $px = self::SPACING[$id];
        self::mark($folder, 'spacing', null, $px === null ? null : "section { padding-top: {$px}px !important; padding-bottom: {$px}px !important; }\n@media (max-width: 600px) { section { padding-top: ".(int) ($px * 0.6).'px !important; padding-bottom: '.(int) ($px * 0.6).'px !important; } }');
    }

    /** Our own block in styles.css, put in place of the one from last time. */
    private static function mark(string $folder, string $name, ?string $top, ?string $bottom): void
    {
        $file = $folder.'/styles.css';
        if (! is_file($file)) {
            throw new RezaiProblem('This website cannot be restyled here. Ask for the change in the chat.');
        }
        $css = (string) preg_replace('~\n?/\* rz-'.$name.' \*/.*?/\* rz-'.$name.' end \*/\n?~s', '', File::get($file));
        $wrap = fn (string $body) => "/* rz-{$name} */\n{$body}\n/* rz-{$name} end */\n";
        if ($top !== null) {
            // An import has to come first, after the charset if there is one.
            $css = preg_match('~^\s*@charset[^;]+;\n?~i', $css, $set) ? $set[0].$wrap($top).substr($css, strlen($set[0])) : $wrap($top).$css;
        }
        if ($bottom !== null) {
            $css = rtrim($css, "\n")."\n".$wrap($bottom);
        }
        File::put($file, $css);
    }

    /** Every stylesheet: the .css files and the <style> blocks in pages. */
    private static function sheets(string $folder): array
    {
        $sheets = [];
        foreach (File::allFiles($folder) as $file) {
            $type = strtolower($file->getExtension());
            if ($type === 'css') {
                $sheets[] = self::clean(File::get($file->getPathname()));
            } elseif ($type === 'html' && preg_match_all('~<style(?![^>]*data-rz)[^>]*>(.*?)</style>~is', File::get($file->getPathname()), $blocks)) {
                array_push($sheets, ...array_map(self::clean(...), $blocks[1]));
            }
        }

        return $sheets;
    }

    private static function clean(string $css): string
    {
        return (string) preg_replace('~/\*.*?\*/~s', '', $css);
    }

    private static function rewrite(string $folder, \Closure $change): void
    {
        foreach (File::allFiles($folder) as $file) {
            $type = strtolower($file->getExtension());
            if ($type === 'css') {
                File::put($file->getPathname(), $change(File::get($file->getPathname())));
            } elseif ($type === 'html') {
                $html = File::get($file->getPathname());
                $new = (string) preg_replace_callback('~(<style(?![^>]*data-rz)[^>]*>)(.*?)(</style>)~is', fn ($m) => $m[1].$change($m[2]).$m[3], $html);
                if ($new !== $html) {
                    File::put($file->getPathname(), $new);
                }
            }
        }
    }

    /** Goes through every "property: value". Returning null leaves it as it is. */
    private static function declarations(string $css, \Closure $each, bool $unwrap = false): string
    {
        $done = (string) preg_replace_callback(self::DECLARATION, function (array $m) use ($each) {
            if (preg_match(self::LEAVE, $m[2])) {
                return $m[0];
            }

            return $m[1].$m[2].$m[3].($each($m[2], $m[4]) ?? $m[4]);
        }, $css);

        // A single block is handed in with a closing ";" added for the pattern; it is taken off again.
        return $unwrap ? substr($done, 0, -2).'}' : $done;
    }

    /** @return list<array{0: string, 1: float}> */
    private static function found(string $value): array
    {
        preg_match_all(self::COLOUR, $value, $m);

        return array_values(array_filter(array_map(self::read(...), $m[0]), fn (array $c) => $c[0] !== null && $c[1] > 0));
    }

    /** @return array{0: string|null, 1: float} the colour as #rrggbb, and how solid it is */
    private static function read(string $colour): array
    {
        $c = strtolower($colour);
        if ($c === 'white' || $c === 'black') {
            return [$c === 'white' ? '#ffffff' : '#000000', 1.0];
        }
        if ($c[0] === '#') {
            $h = substr($c, 1);
            if (strlen($h) <= 4) {
                $h = implode('', array_map(fn ($x) => $x.$x, str_split($h)));
            }

            return ['#'.substr($h, 0, 6), strlen($h) === 8 ? hexdec(substr($h, 6)) / 255 : 1.0];
        }
        if (! preg_match_all('~[\d.]+%?~', $c, $m) || count($m[0]) < 3) {
            return [null, 0.0];
        }
        $alpha = isset($m[0][3]) ? (str_ends_with($m[0][3], '%') ? (float) $m[0][3] / 100 : (float) $m[0][3]) : 1.0;

        return [sprintf('#%02x%02x%02x', min(255, (int) $m[0][0]), min(255, (int) $m[0][1]), min(255, (int) $m[0][2])), $alpha];
    }

    private static function write(string $hex, float $alpha): string
    {
        if ($alpha >= 1) {
            return $hex;
        }
        [$r, $g, $b] = self::rgb($hex);

        return "rgba({$r}, {$g}, {$b}, ".round($alpha, 3).')';
    }

    private static function rgb(string $hex): array
    {
        return [hexdec(substr($hex, 1, 2)), hexdec(substr($hex, 3, 2)), hexdec(substr($hex, 5, 2))];
    }

    private static function light(string $hex): float
    {
        if ($hex === '') {
            return 0.4;
        }
        [$r, $g, $b] = self::rgb($hex);

        return (0.2126 * $r + 0.7152 * $g + 0.0722 * $b) / 255;
    }

    /** A colour with a colour in it, as against a white, grey or near-black. */
    private static function isStrong(string $hex): bool
    {
        [$r, $g, $b] = self::rgb($hex);

        return max($r, $g, $b) - min($r, $g, $b) >= 60;
    }

    private static function mix(string $a, string $b, float $t): string
    {
        $x = self::rgb($a);
        $y = self::rgb($b);

        return sprintf('#%02x%02x%02x', ...array_map(fn ($i) => (int) round($x[$i] + ($y[$i] - $x[$i]) * $t), [0, 1, 2]));
    }
}
