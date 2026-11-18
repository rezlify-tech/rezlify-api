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
 *   condition, state (slug), verified=1, buy_now=1, seller (user id, for a seller's profile),
 *   sort=newest|price_asc|price_desc|popular (most viewed)|hot (in demand: most buyers chatting this week)
 *   f[key]=value  a category's own details, e.g. f[type]=Shoes&f[shoe_size]=EU 43 (needs a sub-category):
 *                 choices match exactly, yes/no details take "yes", numbers take "min-max" (either side optional),
 *                 and text details match any part ("csc" finds "CSC 201").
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

        if (! empty($filters['f']) && is_array($filters['f']) && ! empty($filters['category'])) {
            $this->applyDetails($query, (string) $filters['category'], $filters['f']);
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

    /** Filter by the category's own details. Only details marked filterable for that sub-category count. */
    private function applyDetails(Builder $query, string $categorySlug, array $details): void
    {
        $category = Category::where('slug', $categorySlug)->where('is_active', true)->first();
        if (! $category) {
            return;
        }

        $fields = $category->fields()->where('is_filterable', true)->get()->keyBy('key');
        $pgsql = $query->getConnection()->getDriverName() === 'pgsql';

        foreach ($details as $key => $value) {
            $field = $fields->get($key);
            if (! $field || ! is_string($value) || ! preg_match('/^[a-z0-9_]+$/', (string) $key)) {
                continue;
            }
            $value = mb_substr(trim($value), 0, 60);
            if ($value === '') {
                continue;
            }

            // The key comes from our own category list (checked above), so it's safe inside the SQL.
            $text = $pgsql ? "(specs->>'{$key}')" : "json_extract(specs, '$.{$key}')";

            switch ($field->type) {
                case 'number':
                    [$min, $max] = array_pad(explode('-', $value, 2), 2, '');
                    $number = $pgsql
                        ? "(CASE WHEN {$text} ~ '^[0-9]+(\\.[0-9]+){0,1}$' THEN {$text}::numeric END)"
                        : "CAST({$text} AS REAL)";
                    if (is_numeric($min)) {
                        $query->whereRaw("{$number} >= ?", [(float) $min]);
                    }
                    if (is_numeric($max)) {
                        $query->whereRaw("{$number} <= ?", [(float) $max]);
                    }
                    break;
                case 'text':
                    $query->whereRaw($pgsql ? "{$text} ILIKE ?" : "{$text} LIKE ?", ['%'.addcslashes($value, '%_\\').'%']);
                    break;
                case 'boolean':
                    $query->where("specs->{$key}", 'yes');
                    break;
                default:
                    $query->where("specs->{$key}", $value);
            }
        }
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
