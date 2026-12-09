<?php

namespace App\Support;

use App\Models\Site;
use App\Models\SitePage;
use App\Models\SiteSection;
use Illuminate\Support\Collection;

/**
 * Linked sections. The same part shown on several pages (the sermons on Home and on the Sermons page, the FAQ on About
 * and on Give…) is one thing to the owner: they fill it in once and every copy shows it. Copies share a link_key; saving
 * one copies its words and photos to the others. "Make this one different" clears the key on that copy.
 */
class SiteLinks
{
    /**
     * Links the copies of the same part (same kind and same look) that sit on different pages, one copy per page.
     * A group is linked only when its copies already say the same thing, so nobody's words are lost, unless $merge
     * is set: then the most recently edited copy wins (used once for sites made before linking existed).
     */
    public static function relink(Site $site, bool $merge = false): void
    {
        $sections = $site->sections()->get();

        $groups = $sections->groupBy(fn (SiteSection $s) => $s->type.'|'.$s->variant);

        foreach ($groups as $group) {
            $pages = $group->pluck('site_page_id');
            $copies = $group->count();
            if ($copies < 2 || $pages->unique()->count() !== $copies) {
                continue;
            }

            $first = $group->first();
            $same = $group->every(fn (SiteSection $s) => SiteCarryOver::same($s->content ?? [], $first->content ?? []));
            if (! $same && ! $merge) {
                continue;
            }

            $key = $first->type.'-'.$first->variant;

            if (! $same) {
                $winner = $group->sortByDesc(fn (SiteSection $s) => $s->updated_at?->getTimestamp() ?? 0)->first();
                foreach ($group as $copy) {
                    if ($copy->id !== $winner->id) {
                        $copy->forceFill(['content' => $winner->content ?? []]);
                    }
                }
            }

            foreach ($group as $copy) {
                $copy->forceFill(['link_key' => $key])->save();
            }
        }
    }

    /** Copies what a section now says to every other copy linked to it. */
    public static function spread(SiteSection $section): void
    {
        if (! $section->link_key) {
            return;
        }

        $page = $section->page;
        SiteSection::query()
            ->where('id', '!=', $section->id)
            ->where('link_key', $section->link_key)
            ->whereIn('site_page_id', SitePage::query()->where('site_id', $page->site_id)->select('id'))
            ->get()
            ->each(fn (SiteSection $copy) => $copy->forceFill(['content' => $section->content ?? []])->save());
    }

    /**
     * For each linked section, the titles of the other pages that show it.
     *
     * @param  Collection<int, SitePage>  $pages  with their sections loaded
     * @return array<int, list<string>> section id => page titles
     */
    public static function sharedWith(Collection $pages): array
    {
        $byKey = [];
        foreach ($pages as $page) {
            foreach ($page->sections as $section) {
                if ($section->link_key) {
                    $byKey[$section->link_key][] = [$section->id, $page->title];
                }
            }
        }

        $out = [];
        foreach ($byKey as $copies) {
            if (count($copies) < 2) {
                continue;
            }
            foreach ($copies as [$id]) {
                $out[$id] = collect($copies)->reject(fn ($c) => $c[0] === $id)->pluck(1)->values()->all();
            }
        }

        return $out;
    }
}
