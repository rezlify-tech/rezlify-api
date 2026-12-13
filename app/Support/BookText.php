<?php

namespace App\Support;

/**
 * Checks and repairs on a chapter the AI wrote, for the mistakes a small model keeps making even when told not to:
 * writing Bible verses itself (in whatever wording it likes), gathering them in a "Supporting Passages" section,
 * and speaking about "the preacher" in a book that is meant to be in the preacher's own voice.
 */
class BookText
{
    private const REF = '(?:[1-3]\s?)?[A-Z][a-z]+(?:\s(?:of\s)?[A-Z][a-z]+)?\s\d{1,3}(?::\d{1,3}(?:\s?[-–]\s?\d{1,3})?)?';

    /** True when the text talks about the preacher instead of speaking as the teacher. */
    public static function speaksOfPreacher(string $text): bool
    {
        return (bool) preg_match('/\b(?:the|this|our)\s+(?:preacher|speaker|pastor|minister)\b/iu', $text);
    }

    /**
     * Verse lines the AI typed out become {{Reference}} markers, so the King James words come from our own Bible
     * and not from the AI. Headings that gather "supporting passages" and horizontal rules are dropped.
     */
    public static function clean(string $text): string
    {
        $out = [];
        foreach (preg_split('/\R/u', $text) ?: [] as $line) {
            $t = trim($line);
            if (preg_match('/^#{1,4}\s*(?:supporting|additional|related|further|key)\s+(?:passages?|scriptures?|verses?)\b/iu', $t) || preg_match('/^(?:-{3,}|\*{3,})$/u', $t)) {
                continue;
            }
            $ref = self::verseReference($t);
            $out[] = $ref !== null ? '{{'.$ref.'}}' : $line;
        }

        return trim((string) preg_replace("/\n{3,}/u", "\n\n", implode("\n", $out)));
    }

    /** The reference of a line that is only a typed-out verse, or null. */
    private static function verseReference(string $line): ?string
    {
        $ref = null;
        // - **Proverbs 29:18** – "Where there is no vision..."
        if (preg_match('/^(?:[-*•]\s*)?\**('.self::REF.')\**\s*[–—:-]\s*[“"‘\'].+$/u', $line, $m)) {
            $ref = $m[1];
        // "For by grace are ye saved..." — Ephesians 2:8-9 (KJV)
        } elseif (preg_match('/^[“"‘\'].{12,}[”"’\']\s*[–—-]\s*\**('.self::REF.')\**(?:\s*\([A-Za-z]{2,5}\))?\s*$/u', $line, $m)) {
            $ref = $m[1];
        }

        return $ref !== null && Bible::lookup($ref) !== null ? $ref : null;
    }
}
