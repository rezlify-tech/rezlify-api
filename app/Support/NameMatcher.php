<?php

namespace App\Support;

/**
 * Is this bank account in the same person's name as their BVN/NIN?
 *
 * Banks write names differently ("OKAFOR ADA CHIOMA", "Ada C. Okafor", "MRS ADA OKAFOR"),
 * so we compare words, in any order, ignoring titles and punctuation. Both the first name and
 * the last name on record must appear in the account name. One small typo is forgiven in
 * longer names (e.g. "Oluwaseun" vs "Oluwasheun").
 */
class NameMatcher
{
    private const TITLES = ['MR', 'MRS', 'MISS', 'MS', 'DR', 'ENGR', 'PROF', 'CHIEF', 'ALHAJI', 'ALHAJA', 'PASTOR', 'REV', 'BARR', 'HON', 'SIR'];

    public static function matches(string $accountName, ?string $firstName, ?string $lastName): bool
    {
        $words = self::words($accountName);
        $first = self::words((string) $firstName);
        $last = self::words((string) $lastName);

        if (! $words || ! $first || ! $last) {
            return false;
        }

        return self::contains($words, $first) && self::contains($words, $last);
    }

    /** @return array<int, string> */
    private static function words(string $name): array
    {
        $clean = strtoupper(preg_replace('/[^A-Za-z\s-]/', ' ', $name) ?? '');
        $parts = preg_split('/[\s-]+/', $clean, -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return array_values(array_filter($parts, fn ($w) => strlen($w) > 1 && ! in_array($w, self::TITLES, true)));
    }

    /** Every word of the name part appears in the account name (with one typo allowed in long words). */
    private static function contains(array $haystack, array $needles): bool
    {
        foreach ($needles as $needle) {
            $found = false;
            foreach ($haystack as $word) {
                if ($word === $needle || (strlen($needle) >= 6 && levenshtein($word, $needle) <= 1)) {
                    $found = true;
                    break;
                }
            }
            if (! $found) {
                return false;
            }
        }

        return true;
    }
}
