<?php

namespace App\Services\Listings;

use App\Enums\ListingStatus;
use App\Models\Category;
use App\Models\Listing;
use App\Models\State;
use App\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;

/**
 * Search and filter live listings, the same way the website's filters work.
 *
 * Filters (all optional, from the query string):
 *   q, category (root or sub slug), brand, min_price, max_price (naira),
 *   condition, state (slug), verified=1, buy_now=1, free=1 (given away), seller (user id, for a seller's profile),
 *   sort=newest|price_asc|price_desc|popular (most viewed)|hot (in demand: most buyers chatting this week)
 */
class ListingSearch
{
    public function query(array $filters, ?User $viewer = null): Builder
    {
        $query = Listing::query()
            ->where('status', ListingStatus::Active)
            ->whereNotNull('published_at')
            ->with(Listing::SUMMARY_RELATIONS)
            ->withCount('photos');

        if ($viewer) {
            $query->withExists(['favoritedBy as is_saved' => fn ($q) => $q->where('users.id', $viewer->id)]);
        }

        $term = trim((string) ($filters['q'] ?? ''));
        if ($term !== '') {
            $this->applySearch($query, $term);
        }

        if (! empty($filters['category'])) {
            $ids = $this->categoryIds((string) $filters['category']);
            $query->whereIn('category_id', $ids ?: [0]);
        }

        if (! empty($filters['seller']) && is_string($filters['seller'])) {
            $query->where('user_id', $filters['seller']);
        }

        if (! empty($filters['brand'])) {
            $query->where('specs->brand', (string) $filters['brand']);
        }

        if (is_numeric($filters['min_price'] ?? null)) {
            $query->where('price', '>=', (int) $filters['min_price'] * 100);
        }
        if (is_numeric($filters['max_price'] ?? null)) {
            $query->where('price', '<=', (int) $filters['max_price'] * 100);
        }

        if (! empty($filters['condition'])) {
            $query->whereIn('condition', (array) $filters['condition']);
        }

        if (! empty($filters['state'])) {
            $stateId = State::where('slug', $filters['state'])->value('id');
            $query->where('state_id', $stateId ?: 0);
        }

        if (($filters['free'] ?? null) === '1') {
            $query->where('price', 0);
        }

        if (($filters['verified'] ?? null) === '1') {
            $query->whereHas('user', fn ($q) => $q->whereNotNull('verified_at'));
        }

        if (($filters['buy_now'] ?? null) === '1') {
            $query->where('quantity', '>', 0)->whereHas('user', fn ($q) => $q
                ->whereNotNull('verified_at')
                ->where('status', 'active')
                ->whereHas('payoutAccounts', fn ($p) => $p->where('is_default', true)->whereNotNull('verified_at')));
        }

        match ($filters['sort'] ?? 'newest') {
            'price_asc' => $query->orderBy('price')->orderByDesc('published_at'),
            'price_desc' => $query->orderByDesc('price')->orderByDesc('published_at'),
            'popular' => $query->orderByDesc('views_count')->orderByDesc('published_at'),
            'hot' => $query
                ->withCount(['conversations as recent_chats_count' => fn ($c) => $c->where('created_at', '>=', now()->subDays(7))])
                ->orderByDesc('recent_chats_count')
                ->orderByDesc('views_count')
                ->orderByDesc('published_at'),
            default => $this->newestFirst($query, $term),
        };

        return $query;
    }

    public function paginate(array $filters, ?User $viewer = null): LengthAwarePaginator
    {
        return $this->query($filters, $viewer)
            ->paginate((int) config('rezlify.listings.per_page', 24))
            ->withQueryString();
    }

    /** A root category includes all its sub-categories. */
    public function categoryIds(string $slug): array
    {
        $category = Category::where('slug', $slug)->where('is_active', true)->first();
        if (! $category) {
            return [];
        }

        return Category::where('parent_id', $category->id)->pluck('id')->push($category->id)->all();
    }

    /**
     * Full-text search on PostgreSQL, plus a "squashed" match so "mac book" finds "MacBook",
     * plus an exact brand match so "Apple" finds iPhones and MacBooks.
     */
    private function applySearch(Builder $query, string $term): void
    {
        $compact = '%'.str_replace(' ', '', mb_strtolower($term)).'%';

        if ($query->getConnection()->getDriverName() === 'pgsql') {
            $query->where(function (Builder $w) use ($term, $compact) {
                $w->whereRaw("search_vector @@ websearch_to_tsquery('english', ?)", [$term])
                    ->orWhereRaw("replace(lower(title), ' ', '') like ?", [$compact])
                    ->orWhereRaw("lower(specs->>'brand') = ?", [mb_strtolower($term)]);
            });

            return;
        }

        $query->where(function (Builder $w) use ($term, $compact) {
            $w->whereRaw("replace(lower(title), ' ', '') like ?", [$compact])
                ->orWhere('specs->brand', $term);
        });
    }

    /** Boosted first, then most relevant (when searching), then newest. */
    private function newestFirst(Builder $query, string $term): void
    {
        $query->orderByRaw('CASE WHEN boosted_until > CURRENT_TIMESTAMP THEN 0 ELSE 1 END');

        if ($term !== '' && $query->getConnection()->getDriverName() === 'pgsql') {
            $query->orderByRaw("ts_rank(search_vector, websearch_to_tsquery('english', ?)) DESC", [$term]);
        }

        $query->orderByDesc('published_at');
    }
}
