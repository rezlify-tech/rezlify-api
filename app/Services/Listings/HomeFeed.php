<?php

namespace App\Services\Listings;

use App\Enums\ListingStatus;
use App\Models\Category;
use App\Models\Listing;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * The homepage feed: ads picked from what this person has been searching for and looking at,
 * then the newest ads to fill the rest.
 *
 *   1. Picked for you (up to 30): ads matching their interests, most important interest first,
 *      taking turns between interests so one search doesn't fill everything.
 *   2. If that's under 30: more ads from the same wider categories (searched "iPhone 13",
 *      so other phones are a good guess).
 *   3. Fresh listings: the newest ads not already shown, up to 50 in total.
 *
 * Interests come from the website (kept on the person's own device), strongest first:
 *   terms      what they searched for, e.g. ["iphone 13", "ps5"]
 *   categories categories they searched or browsed, e.g. ["phones", "laptops"]
 */
class HomeFeed
{
    public const TOTAL = 50;

    public const FOR_YOU = 30;

    private const PER_INTEREST = 12;

    public function __construct(private ListingSearch $search) {}

    /**
     * @param  list<string>  $terms
     * @param  list<string>  $categories
     * @return array{forYou: Collection<int, Listing>, fresh: Collection<int, Listing>}
     */
    public function build(array $terms, array $categories, ?User $viewer = null): array
    {
        $interests = $this->interleave(
            array_map(fn ($t) => ['q' => $t], $terms),
            array_map(fn ($c) => ['category' => $c], $categories),
        );

        // 1. Each interest's best matches, then take turns: 1st of each, 2nd of each…
        $lists = [];
        foreach ($interests as $filters) {
            $lists[] = $this->search->query($filters, $viewer)->limit(self::PER_INTEREST)->get();
        }
        $forYou = $this->roundRobin($lists, self::FOR_YOU);

        // 2. Not enough? Widen to the parent categories of what they like.
        if ($forYou->count() < self::FOR_YOU && $interests !== []) {
            $roots = $this->rootSlugs($categories, $forYou);
            foreach ($roots as $root) {
                $need = self::FOR_YOU - $forYou->count();
                if ($need <= 0) {
                    break;
                }
                $more = $this->search->query(['category' => $root], $viewer)
                    ->whereNotIn('listings.id', $forYou->pluck('id'))
                    ->limit($need)
                    ->get();
                $forYou = $forYou->concat($more);
            }
        }

        // Don't recommend people their own ads.
        if ($viewer) {
            $forYou = $forYou->reject(fn (Listing $l) => $l->user_id === $viewer->id)->values();
        }

        // 3. Fill up with the newest ads.
        $fresh = $this->search->query(['sort' => 'newest'], $viewer)
            ->whereNotIn('listings.id', $forYou->pluck('id')->all() ?: [''])
            ->limit(self::TOTAL - $forYou->count())
            ->get();

        return ['forYou' => $forYou, 'fresh' => $fresh];
    }

    /** a1, b1, a2, b2… so searches and categories share the top spots. */
    private function interleave(array $a, array $b): array
    {
        $out = [];
        for ($i = 0, $n = max(count($a), count($b)); $i < $n; $i++) {
            if (isset($a[$i])) {
                $out[] = $a[$i];
            }
            if (isset($b[$i])) {
                $out[] = $b[$i];
            }
        }

        return $out;
    }

    /** @param  list<Collection<int, Listing>>  $lists */
    private function roundRobin(array $lists, int $limit): Collection
    {
        $picked = collect();
        $seen = [];
        $round = 0;

        while ($picked->count() < $limit) {
            $added = false;
            foreach ($lists as $list) {
                $item = $list->get($round);
                if (! $item) {
                    continue;
                }
                $added = true;
                if (isset($seen[$item->id])) {
                    continue;
                }
                $seen[$item->id] = true;
                $picked->push($item);
                if ($picked->count() >= $limit) {
                    break;
                }
            }
            if (! $added) {
                break;
            }
            $round++;
        }

        return $picked;
    }

    /**
     * Wider categories to fill from: the parents of the categories they like,
     * and of the ads already picked (covers interests that were only search words).
     *
     * @return list<string>
     */
    private function rootSlugs(array $categorySlugs, Collection $picked): array
    {
        $ids = Category::whereIn('slug', $categorySlugs)->pluck('id')
            ->concat($picked->pluck('category_id'))
            ->unique()
            ->values();

        if ($ids->isEmpty()) {
            return [];
        }

        $cats = Category::whereIn('id', $ids)->get(['id', 'parent_id']);
        $rootIds = $cats->map(fn ($c) => $c->parent_id ?? $c->id)->unique()->values();

        // Keep the order of interest: most liked first.
        $order = $ids->map(fn ($id) => optional($cats->firstWhere('id', $id))->parent_id ?? $id)->unique()->values();

        $slugs = Category::whereIn('id', $rootIds)->where('is_active', true)->pluck('slug', 'id');

        return $order->map(fn ($id) => $slugs[$id] ?? null)->filter()->values()->all();
    }
}
