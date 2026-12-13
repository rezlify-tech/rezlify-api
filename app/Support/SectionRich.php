<?php

namespace App\Support;

/**
 * Words with their own look (a colour, size, weight or font on some of the letters), kept beside a section's plain text:
 *
 *   content.title = "Come as you are"
 *   content.rich.title = [ {t:"Come as ", ...}, {t:"you", c:"#dc2626", w:800}, {t:" are"} ]
 *
 * Only a short list of known looks is ever kept, so a page can never carry markup or a stray style from here.
 */
class SectionRich
{
    public const SIZES = ['sm', 'lg', 'xl', 'xxl'];

    public const WEIGHTS = [400, 500, 600, 700, 800];

    public const FONTS = ['playfair', 'lora', 'montserrat', 'script'];

    private const MAX_FIELDS = 20;

    private const MAX_RUNS = 60;

    private const MAX_ITEMS = 200;

    private const MAX_TEXT = 2000;

    /** The section's content with its `rich` part cleaned. Anything that is not a known look is dropped. */
    public static function clean(array $content): array
    {
        // Each item of a list (an event, a pastor…) can carry the same kind of note for its own words.
        if (isset($content['items']) && is_array($content['items'])) {
            foreach (array_slice(array_keys($content['items']), 0, self::MAX_ITEMS) as $at) {
                $item = $content['items'][$at];
                if (is_array($item) && array_key_exists('rich', $item)) {
                    $content['items'][$at] = self::cleanFields($item);
                }
            }
        }

        return self::cleanFields($content);
    }

    /** One object's own `rich` note, cleaned. */
    private static function cleanFields(array $content): array
    {
        if (! array_key_exists('rich', $content)) {
            return $content;
        }

        $out = [];
        $rich = is_array($content['rich']) ? $content['rich'] : [];
        foreach (array_slice($rich, 0, self::MAX_FIELDS, true) as $key => $runs) {
            if (! is_string($key) || ! preg_match('/^[A-Za-z][A-Za-z0-9]{0,30}$/', $key) || ! is_array($runs)) {
                continue;
            }
            $clean = [];
            foreach (array_slice(array_values($runs), 0, self::MAX_RUNS) as $run) {
                $one = self::run($run);
                if ($one !== null) {
                    $clean[] = $one;
                }
            }
            // Plain words need no note: only fields with some look are kept.
            if (collect($clean)->contains(fn (array $r) => count($r) > 1)) {
                $out[$key] = $clean;
            }
        }

        if ($out) {
            $content['rich'] = $out;
        } else {
            unset($content['rich']);
        }

        return $content;
    }

    private static function run(mixed $run): ?array
    {
        if (! is_array($run) || ! isset($run['t']) || ! is_string($run['t']) || $run['t'] === '') {
            return null;
        }

        $one = ['t' => mb_substr($run['t'], 0, self::MAX_TEXT)];
        if (isset($run['c']) && is_string($run['c']) && preg_match('/^#[0-9a-fA-F]{6}$/', $run['c'])) {
            $one['c'] = strtolower($run['c']);
        }
        if (isset($run['s']) && in_array($run['s'], self::SIZES, true)) {
            $one['s'] = $run['s'];
        }
        if (isset($run['w']) && is_numeric($run['w']) && in_array((int) $run['w'], self::WEIGHTS, true)) {
            $one['w'] = (int) $run['w'];
        }
        if (isset($run['f']) && in_array($run['f'], self::FONTS, true)) {
            $one['f'] = $run['f'];
        }
        if (! empty($run['i'])) {
            $one['i'] = true;
        }
        if (! empty($run['u'])) {
            $one['u'] = true;
        }

        return $one;
    }
}
