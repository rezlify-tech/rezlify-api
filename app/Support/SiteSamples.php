<?php

namespace App\Support;

/**
 * The made-up rows a new website starts with: sermons, events, reviews, people and books that look real and carry no
 * [brackets]. Left as they are they would go live as if true, so the website screen points them out before publishing.
 */
class SiteSamples
{
    /** Lists whose sample rows say something happened or somebody said something. */
    private const TYPES = ['sermons', 'events', 'reviews', 'team', 'books'];

    /** @var array<string, list<array>>|null */
    private static ?array $rows = null;

    /** How many rows of this section are still exactly as a design wrote them. */
    public static function count(string $type, ?array $content): int
    {
        $items = $content['items'] ?? null;
        if (! in_array($type, self::TYPES, true) || ! is_array($items) || $items === []) {
            return 0;
        }

        $samples = self::rows()[$type] ?? [];

        return count(array_filter($items, fn ($row) => is_array($row) && array_filter($samples, fn (array $sample) => self::same($row, $sample)) !== []));
    }

    /** The same words in every box. A photo added to a made-up person does not make them real. */
    private static function same(array $row, array $sample): bool
    {
        $words = function (array $one): array {
            unset($one['photo']);
            $one = array_filter($one, fn ($value) => $value !== '' && $value !== null);
            ksort($one);

            return $one;
        };

        return $words($row) === $words($sample);
    }

    /** @return array<string, list<array>> every design's sample rows, by kind of section */
    private static function rows(): array
    {
        if (self::$rows !== null) {
            return self::$rows;
        }
        self::$rows = [];
        foreach (SiteTemplates::startable() as $key) {
            foreach (SiteStarter::pages($key) as $page) {
                foreach ($page['sections'] as [$type, , $content]) {
                    if (in_array($type, self::TYPES, true)) {
                        foreach (array_filter($content['items'] ?? [], 'is_array') as $row) {
                            // Rows in [brackets] show they are samples by themselves.
                            if (! preg_match('/\[[^\]]*\]/', implode(' ', array_filter($row, 'is_string')))) {
                                self::$rows[$type][] = $row;
                            }
                        }
                    }
                }
            }
        }

        return self::$rows;
    }
}
