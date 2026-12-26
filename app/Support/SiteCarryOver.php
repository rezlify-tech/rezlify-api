<?php

namespace App\Support;

use App\Models\Site;
use App\Models\SitePage;

/**
 * Moves what an owner has written from one design to another.
 *
 * A new design starts with its own starter pages and words. Anything the owner changed from the old design's
 * starter (their words, photos, rows, hidden parts and switches) is carried into the matching part of the new one.
 * Starter words they never touched stay as the new design's own. Parts the new design can't show are left out of it,
 * and are still in the backup, so going back to the old design brings them back.
 */
class SiteCarryOver
{
    /** Kinds of section every design can show, whether or not its starter pages use them. */
    private const SHOWABLE = [
        'hero', 'about', 'services', 'products', 'gallery', 'reviews', 'team', 'pricing', 'stats', 'steps',
        'events', 'give', 'faq', 'contact', 'map', 'cta', 'text', 'booking', 'menu', 'rsvp', 'form',
    ];

    /**
     * Fills the freshly seeded pages of $site from $backup (made by Site::designBackup() before the switch).
     *
     * @return array{kept: int, left: int} how many edited parts moved across, and how many had no place in the new design
     */
    public static function apply(Site $site, array $backup): array
    {
        $oldStarter = collect(SiteStarter::pages($backup['template_key']))->keyBy('key');
        // Every design on offer draws every kind of section. A retired design keeps its own shorter list.
        $retired = array_column(SiteTemplates::catalogue()['retired'], 'key');
        $showable = in_array($site->template_key, $retired, true)
            ? array_unique(array_merge(self::SHOWABLE, self::startingTypes($site->template_key)))
            : array_diff(SiteSectionTypes::TYPES, ['listings', 'footer']);
        $kept = 0;
        $left = 0;

        $pages = $site->pages()->with('sections')->get()->keyBy('key');

        foreach ($backup['pages'] as $oldPage) {
            $starterPage = $oldStarter->get($oldPage['key']);
            $page = $pages->get($oldPage['key']);
            $added = false;

            if (! $page) {
                // A page the new design doesn't have: keep it only if the owner made or changed it.
                if ($starterPage && ! self::pageEdited($oldPage, $starterPage)) {
                    continue;
                }
                $page = self::addPage($site, $oldPage);
                if (! $page) {
                    $left += max(1, count($oldPage['sections'] ?? []));

                    continue;
                }
                $pages->put($page->key, $page);
                $added = true;
                $kept++;
            } else {
                $kept += self::carryPageSettings($page, $oldPage, $starterPage);
            }

            $placed = self::carrySections($page, $oldPage['sections'] ?? [], $starterPage['sections'] ?? [], $showable, $site->template_key, $left);
            $kept += $placed;

            // A page brought over only for parts this design can't show would be an empty page: drop it.
            if ($added && $page->sections()->count() === 0) {
                $page->delete();
                $pages->forget($oldPage['key']);
                $kept--;
            }
        }

        return ['kept' => $kept, 'left' => $left];
    }

    /** Page names, visibility and search text the owner changed. */
    private static function carryPageSettings(SitePage $page, array $old, ?array $starter): int
    {
        $changes = [];
        if ($starter === null || ($old['title'] ?? null) !== $starter['title']) {
            $changes['title'] = $old['title'];
        }
        if ($starter !== null && ($old['is_visible'] ?? true) !== ($starter['visible'] ?? true)) {
            $changes['is_visible'] = $old['is_visible'];
        }
        if ($starter !== null && ($old['show_in_menu'] ?? true) !== ($starter['menu'] ?? true)) {
            $changes['show_in_menu'] = $old['show_in_menu'];
        }
        if (! empty($old['menu_parent'])) {
            $changes['menu_parent'] = $old['menu_parent'];
        }
        foreach (['seo_title', 'seo_description'] as $field) {
            if (! empty($old[$field])) {
                $changes[$field] = $old[$field];
            }
        }
        if ($changes === []) {
            return 0;
        }
        $page->forceFill($changes)->save();

        return 1;
    }

    /** A page the new design lacks, brought over with its sections as they are. Null when there is no room or the address is taken. */
    private static function addPage(Site $site, array $old): ?SitePage
    {
        if ($site->pages()->count() >= SiteSectionTypes::MAX_PAGES) {
            return null;
        }
        $slug = $old['slug'];
        if ($site->pages()->where('slug', $slug)->exists()) {
            $slug = ($slug === '' ? 'page' : $slug).'-old';
            if ($site->pages()->where('slug', $slug)->exists()) {
                return null;
            }
        }

        $page = $site->pages()->create([
            'key' => $old['key'],
            'slug' => $slug,
            'title' => $old['title'],
            'position' => $site->pages()->count(),
            'show_in_menu' => $old['show_in_menu'] ?? true,
            'menu_parent' => $old['menu_parent'] ?? null,
            'seo_title' => $old['seo_title'] ?? null,
            'seo_description' => $old['seo_description'] ?? null,
        ]);
        $page->forceFill(['is_visible' => $old['is_visible'] ?? true])->save();

        return $page->setRelation('sections', collect());
    }

    /** @return int how many sections the owner had changed that now sit in the new design */
    private static function carrySections(SitePage $page, array $oldSections, array $starterSections, array $showable, string $newTemplate, int &$left): int
    {
        $kept = 0;
        $newByType = [];
        foreach ($page->sections as $section) {
            $newByType[$section->type][] = $section;
        }
        $starterByType = [];
        foreach ($starterSections as [$type, $variant, $content, $settings]) {
            $starterByType[$type][] = ['content' => $content, 'settings' => $settings];
        }
        $seen = [];

        foreach ($oldSections as $old) {
            $type = $old['type'];
            $n = $seen[$type] = ($seen[$type] ?? -1) + 1;
            $starter = $starterByType[$type][$n] ?? null;
            $edited = $starter === null
                || ! self::same($old['content'] ?? [], $starter['content'])
                || ! self::same($old['settings'] ?? [], $starter['settings'])
                || ($old['is_visible'] ?? true) === false;

            $target = $newByType[$type][$n] ?? null;

            if ($target) {
                if (! $edited) {
                    continue;
                }
                $merged = [
                    'content' => self::mergeContent($target->content ?? [], $old['content'] ?? [], $starter['content'] ?? []),
                    'settings' => self::mergeSettings($target->settings ?? [], $old['settings'] ?? [], $starter['settings'] ?? []),
                    'is_visible' => $old['is_visible'] ?? true,
                ];
                // Count it only when something really came across (the two designs may share no field names).
                if (! self::same($merged['content'], $target->content ?? []) || ! self::same($merged['settings'], $target->settings ?? []) || $merged['is_visible'] !== $target->is_visible) {
                    $target->forceFill($merged)->save();
                    $kept++;
                }

                continue;
            }

            // No matching part in the new design: add it to the end of the page if the owner changed it and it can be shown.
            if (! $edited) {
                continue;
            }
            if (! in_array($type, $showable, true) || $page->sections->count() >= SiteSectionTypes::MAX_SECTIONS_PER_PAGE) {
                $left++;

                continue;
            }
            $added = $page->sections()->create([
                'type' => $type,
                'variant' => self::variantFor($page, $type, $old['variant']),
                'position' => $page->sections->count(),
                'content' => $old['content'] ?? [],
                'settings' => $old['settings'] ?? [],
            ]);
            $added->forceFill(['is_visible' => $old['is_visible'] ?? true])->save();
            $page->sections->push($added);
            $kept++;
        }

        return $kept;
    }

    /** The look for a part added from the old design: what the new design uses for that kind, else the old one. */
    private static function variantFor(SitePage $page, string $type, string $old): string
    {
        return $page->sections->firstWhere('type', $type)?->variant ?? $old;
    }

    /**
     * The new section's content, with the owner's own words laid over it. Only fields the new section has, only where
     * the owner changed them from the old starter, and only where the shape fits (a row list stays a row list).
     */
    public static function mergeContent(array $new, array $old, array $starter): array
    {
        foreach ($new as $key => $value) {
            if (! array_key_exists($key, $old)) {
                continue;
            }
            $mine = $old[$key];
            if (array_key_exists($key, $starter) && self::same($mine, $starter[$key])) {
                continue; // still the old design's starter wording; the new design keeps its own
            }
            if (is_array($value) !== is_array($mine)) {
                continue;
            }
            if (is_array($value) && ! self::sameShape($value, $mine)) {
                continue;
            }
            $new[$key] = $mine;
        }

        return $new;
    }

    /** Switches the owner turned on or off, where the new section has the same switch. */
    public static function mergeSettings(array $new, array $old, array $starter): array
    {
        foreach ($new as $key => $value) {
            if (array_key_exists($key, $old) && (! array_key_exists($key, $starter) || $old[$key] !== $starter[$key])) {
                $new[$key] = $old[$key];
            }
        }

        return $new;
    }

    /** Same words, whatever order the database handed the fields back in. */
    public static function same(mixed $a, mixed $b): bool
    {
        return is_array($a) && is_array($b) ? $a == $b : $a === $b;
    }

    /** Whether two lists (or two sets of named fields) hold the same kind of thing. */
    public static function sameShape(array $new, array $old): bool
    {
        if (array_is_list($new) !== array_is_list($old) && $new !== [] && $old !== []) {
            return false;
        }
        if ($new === [] || $old === []) {
            return true;
        }
        if (! array_is_list($new)) {
            return array_diff(array_keys($new), array_keys($old)) === [];
        }
        $a = reset($new);
        $b = reset($old);
        if (is_array($a) !== is_array($b)) {
            return false;
        }

        return ! is_array($a) || array_diff(array_keys($a), array_keys($b)) === [];
    }

    private static function pageEdited(array $old, array $starter): bool
    {
        if ($old['title'] !== $starter['title']) {
            return true;
        }
        foreach ($old['sections'] ?? [] as $i => $section) {
            [$type, , $content, $settings] = $starter['sections'][$i] ?? [null, null, null, null];
            if ($type !== $section['type'] || ! self::same($section['content'] ?? [], $content) || ! self::same($section['settings'] ?? [], $settings) || ($section['is_visible'] ?? true) === false) {
                return true;
            }
        }

        return count($old['sections'] ?? []) !== count($starter['sections']);
    }

    /** @return string[] the kinds of section a design's own starter pages use */
    private static function startingTypes(string $templateKey): array
    {
        $types = [];
        foreach (SiteStarter::pages($templateKey) as $page) {
            foreach ($page['sections'] as [$type]) {
                $types[] = $type;
            }
        }

        return $types;
    }
}
