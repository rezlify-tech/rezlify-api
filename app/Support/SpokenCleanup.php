<?php

namespace App\Support;

/**
 * The plain, no-AI part of tidying a spoken sermon: the runs of "Okay. Okay. Okay." and "Huh? Huh?" that speech
 * recognition writes where a room answers back, repeated sentences, and (when asked) the preacher's calls to the audience.
 */
class SpokenCleanup
{
    /** Words that, alone in a sentence, are a reply or a pause and not part of the sermon. */
    private const FILLER = ['okay', 'ok', 'huh', 'eh', 'yes', 'yeah', 'right', 'amen', 'hmm', 'ah', 'alright', 'oh', 'ooh', 'mm', 'uh', 'um', 'so', 'now'];

    /** Filler that is never worth keeping, even on its own. */
    private const NOISE = ['huh', 'eh', 'hmm', 'ah', 'oh', 'ooh', 'mm', 'uh', 'um'];

    /** Calls to the audience, removed at full strength. */
    private const CALLS = '/^(are you (following|with) me|are you following|did you (get|hear) (it|me)|do you (get|understand|follow)( it| me| what i\'?m (saying|trying to (show|teach) you))?|do you hear me|can i continue|are we (together|there)|look at me|please listen to me|listen to me|are you there|praise god|hallelujah|you see|say amen|somebody (say|shout) \w+|am i making sense)$/i';

    /** @return list<string> */
    public static function sentences(string $text): array
    {
        $text = trim((string) preg_replace('/\s+/u', ' ', $text));
        if ($text === '') {
            return [];
        }

        return array_values(array_filter(preg_split('/(?<=[.!?])\s+/u', $text) ?: [], fn ($s) => trim($s) !== ''));
    }

    private static function words(string $sentence): array
    {
        $plain = mb_strtolower((string) preg_replace('/[^\p{L}\p{N}\' ]+/u', ' ', $sentence));

        return array_values(array_filter(explode(' ', $plain), fn ($w) => $w !== ''));
    }

    private static function isFiller(string $sentence): bool
    {
        $w = self::words($sentence);

        return $w !== [] && count($w) <= 3 && count(array_diff($w, self::FILLER)) === 0;
    }

    private static function isNoise(string $sentence): bool
    {
        $w = self::words($sentence);

        return $w !== [] && count($w) <= 3 && count(array_diff($w, self::NOISE)) === 0;
    }

    public static function clean(string $text, bool $full): string
    {
        $all = self::sentences($text);
        $filler = array_map(fn ($s) => self::isFiller($s), $all);
        $kept = [];

        foreach ($all as $i => $s) {
            $neighbour = ($i > 0 && $filler[$i - 1]) || ($i < count($all) - 1 && $filler[$i + 1]);
            if (self::isNoise($s) || ($filler[$i] && $neighbour)) {
                continue;
            }
            if ($full && preg_match(self::CALLS, trim(rtrim(trim($s), '.!?')))) {
                continue;
            }
            // The same sentence twice in a row is the preacher repeating, or the recogniser stuttering.
            if ($kept !== [] && mb_strtolower($kept[count($kept) - 1]) === mb_strtolower($s)) {
                continue;
            }
            $kept[] = $s;
        }

        return implode(' ', $kept);
    }

    /**
     * Cuts text into pieces of about $words words, at sentence ends.
     *
     * @return list<string>
     */
    public static function windows(string $text, int $words): array
    {
        $out = [];
        $cur = [];
        $n = 0;
        foreach (self::sentences($text) as $s) {
            $cur[] = $s;
            $n += count(preg_split('/\s+/u', trim($s)) ?: []);
            if ($n >= $words) {
                $out[] = implode(' ', $cur);
                $cur = [];
                $n = 0;
            }
        }
        if ($cur !== []) {
            // A short tail joins the piece before it instead of being sent alone.
            if ($out !== [] && $n < $words / 3) {
                $out[count($out) - 1] .= ' '.implode(' ', $cur);
            } else {
                $out[] = implode(' ', $cur);
            }
        }

        return $out;
    }

    public static function wordCount(string $text): int
    {
        return preg_match_all('/\S+/u', $text);
    }
}
