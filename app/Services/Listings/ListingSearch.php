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
            // The owner of a business that didn't renew still sees its ads on their own page.
            ->when(($filters['include_lapsed_shop'] ?? false) !== true, fn ($q) => $q->visibleToPublic())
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

        // "Parts that fit my car": the ad names that vehicle, or says it fits any.
        if (! empty($filters['fit_make']) && is_string($filters['fit_make'])) {
            $make = mb_strtolower(trim($filters['fit_make']));
            $model = is_string($filters['fit_model'] ?? null) ? mb_strtolower(trim($filters['fit_model'])) : '';
            $year = is_numeric($filters['fit_year'] ?? null) ? (int) $filters['fit_year'] : 0;
            $query->where(fn ($w) => $w->where('specs->fit', 'Any vehicle')->orWhereHas('fits', function ($f) use ($make, $model, $year) {
                $f->whereRaw('lower(make) = ?', [$make]);
                if ($model !== '') {
                    $f->where(fn ($m) => $m->whereNull('model')->orWhereRaw('lower(model) = ?', [$model]));
                }
                if ($year) {
                    $f->where(fn ($y) => $y->whereNull('year_from')->orWhere('year_from', '<=', $year))
                        ->where(fn ($y) => $y->whereNull('year_to')->orWhere('year_to', '>=', $year));
                }
            }));
        }

        // Property: everything it takes to move in.
        if (is_numeric($filters['max_total'] ?? null)) {
            $query->where('total_cost', '<=', (int) $filters['max_total'] * 100);
        }

        if (! empty($filters['seller']) && is_string($filters['seller'])) {
            $query->where('user_id', $filters['seller']);
        }

        if (! empty($filters['shop']) && is_numeric($filters['shop'])) {
            $query->where('shop_id', (int) $filters['shop']);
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
            if (! \App\Support\BuyNow::open()) {
                $query->whereRaw('1 = 0');
            }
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
     * Search words. An ad matches when EVERY word is found somewhere:
     * the title or description (full text, so "phones" finds "phone"), part of a title word
     * ("watch" finds "wristwatch"), the category ("laptop" finds ads in Laptops), or the
     * brand / model / type / item details ("samsung", "sneakers").
     * Also: the whole phrase squashed, so "mac book" finds "MacBook".
     */
    private function applySearch(Builder $query, string $term): void
    {
        $pgsql = $query->getConnection()->getDriverName() === 'pgsql';
        $compact = '%'.$this->likeEscape(str_replace(' ', '', mb_strtolower($term))).'%';
        $words = $this->words($term);

        $query->where(function (Builder $outer) use ($words, $compact, $pgsql) {
            // Every word matches somewhere.
            if ($words) {
                $outer->where(function (Builder $all) use ($words, $pgsql) {
                    foreach ($words as $word) {
                        $all->where(fn (Builder $w) => $this->wordMatches($w, $word, $pgsql));
                    }
                });
            }
            // Or the whole phrase without spaces ("mac book" -> "macbook").
            $outer->orWhereRaw("replace(lower(title), ' ', '') like ?", [$compact]);
        });
    }

    private function wordMatches(Builder $w, string $word, bool $pgsql): void
    {
        $like = '%'.$this->likeEscape($word).'%';
        $details = $pgsql
            ? "lower(coalesce(specs->>'brand','') || ' ' || coalesce(specs->>'model','') || ' ' || coalesce(specs->>'type','') || ' ' || coalesce(specs->>'item','') || ' ' || coalesce(specs->>'native_style','') || ' ' || coalesce(specs->>'shoe_style',''))"
            : "lower(coalesce(json_extract(specs,'$.brand'),'') || ' ' || coalesce(json_extract(specs,'$.model'),'') || ' ' || coalesce(json_extract(specs,'$.type'),'') || ' ' || coalesce(json_extract(specs,'$.item'),'') || ' ' || coalesce(json_extract(specs,'$.native_style'),'') || ' ' || coalesce(json_extract(specs,'$.shoe_style'),''))";

        if ($pgsql) {
            $w->whereRaw("search_vector @@ plainto_tsquery('english', ?)", [$word]);
        }
        $w->orWhereRaw('lower(title) like ?', [$like])
            ->orWhereRaw("{$details} like ?", [$like]);

        $categoryIds = $this->categoriesNamed($word);
        if ($categoryIds) {
            $w->orWhereIn('category_id', $categoryIds);
        }
    }

    /** Categories whose name contains the word ("laptop" -> Laptops; "phone" -> Mobile Phones, Phones & Tablets and its sub-categories). */
    private function categoriesNamed(string $word): array
    {
        if (mb_strlen($word) < 3) {
            return [];
        }
        // "laptops" and "laptop" both match "Laptops".
        $stem = preg_replace('/(es|s)$/', '', $word);
        $matches = Category::query()->where('is_active', true)
            ->whereRaw('lower(name) like ?', ['%'.$this->likeEscape(mb_strlen($stem) >= 3 ? $stem : $word).'%'])
            ->pluck('id');
        if ($matches->isEmpty()) {
            return [];
        }

        return Category::whereIn('parent_id', $matches)->pluck('id')->merge($matches)->unique()->values()->all();
    }

    /** @return list<string> lowercased search words, without filler like "for" or "sale" */
    private function words(string $term): array
    {
        $stop = ['a', 'an', 'the', 'for', 'in', 'on', 'of', 'and', 'with', 'to', 'at', 'is', 'sale', 'buy', 'cheap', 'price', 'want', 'need', 'selling'];
        $words = preg_split('/[^\pL\pN.+]+/u', mb_strtolower($term), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return array_values(array_slice(array_unique(array_filter(
            $words,
            fn ($w) => mb_strlen($w) >= 2 && ! in_array($w, $stop, true),
        )), 0, 6));
    }

    private function likeEscape(string $value): string
    {
        return addcslashes($value, '%_\\');
    }

    /** Boosted first, then most relevant (when searching), then newest. */
    private function newestFirst(Builder $query, string $term): void
    {
        $query->orderByRaw('CASE WHEN boosted_until > ? THEN 0 ELSE 1 END', [now()->toDateTimeString()]);

        if ($term !== '' && $query->getConnection()->getDriverName() === 'pgsql') {
            $query->orderByRaw("ts_rank(search_vector, websearch_to_tsquery('english', ?)) DESC", [$term]);
        }

        // Browsing: each seller's first three of a day come before anyone's fourth, so one seller can't fill the screen.
        if ($term === '') {
            $query->orderByRaw('date(listings.published_at) DESC')->orderByRaw(
                "(SELECT COUNT(*) FROM listings AS same WHERE same.user_id = listings.user_id AND same.status = 'active' AND same.deleted_at IS NULL"
                .' AND date(same.published_at) = date(listings.published_at)'
                .' AND (same.published_at > listings.published_at OR (same.published_at = listings.published_at AND same.id > listings.id))) / 3'
            );
        }

        $query->orderByDesc('published_at');
    }
}
