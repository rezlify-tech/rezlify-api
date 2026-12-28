<?php

namespace App\Support;

use App\Models\Site;
use App\Models\SiteProduct;
use Illuminate\Http\Request;

/**
 * One slice of a website's visible products, with search, category, tab, price and sort, so a shop with thousands of
 * products never has to send them all at once. The live shop and the editor's preview both use it.
 *
 * Parameters: offset, limit (at most 60), q, category, categories (comma list), ids (comma list, kept in the order
 * given), exclude (one id), slug (one product), tab (new, sale, featured), min and max (naira), sort (arranged, newest, name, price_low,
 * price_high).
 */
class SiteProductSlice
{
    /** @return array{data: array, total: int, all: int, categories: array} */
    public static function run(Site $site, Request $request): array
    {
        $request->validate([
            'offset' => ['sometimes', 'integer', 'min:0', 'max:100000'],
            'limit' => ['sometimes', 'integer', 'min:1', 'max:60'],
            'q' => ['sometimes', 'nullable', 'string', 'max:80'],
            'category' => ['sometimes', 'nullable', 'string', 'max:40'],
            'categories' => ['sometimes', 'nullable', 'string', 'max:600'],
            'ids' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'exclude' => ['sometimes', 'nullable', 'integer'],
            'slug' => ['sometimes', 'nullable', 'string', 'max:140'],
            'tab' => ['sometimes', 'nullable', 'in:new,sale,featured'],
            'min' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:100000000'],
            'max' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:100000000'],
            'sort' => ['sometimes', 'nullable', 'in:arranged,newest,name,price_low,price_high'],
        ]);

        $visible = fn () => $site->products()->where('is_visible', true);
        $query = $visible();

        if (($q = trim((string) $request->query('q', ''))) !== '') {
            $like = '%'.mb_strtolower($q).'%';
            $query->where(fn ($w) => $w->whereRaw('LOWER(name) LIKE ?', [$like])->orWhereRaw('LOWER(COALESCE(category, \'\')) LIKE ?', [$like]));
        }
        if (($category = (string) $request->query('category', '')) !== '') {
            $query->where('category', $category);
        }
        if (($categories = (string) $request->query('categories', '')) !== '') {
            $query->whereIn('category', array_slice(array_values(array_filter(array_map('trim', explode(',', $categories)))), 0, 20));
        }
        $ids = [];
        if (($list = (string) $request->query('ids', '')) !== '') {
            $ids = array_slice(array_values(array_filter(array_map('intval', explode(',', $list)))), 0, 60);
            $query->whereIn('id', $ids);
        }
        if ($request->filled('slug')) {
            $query->where('slug', (string) $request->query('slug'));
        }
        if ($request->filled('exclude')) {
            $query->where('id', '!=', (int) $request->query('exclude'));
        }
        match ($request->query('tab')) {
            'new' => $query->where('created_at', '>=', now()->subDays(30)),
            'sale' => $query->whereNotNull('compare_at_price')->whereColumn('compare_at_price', '>', 'price'),
            'featured' => $query->where('is_featured', true),
            default => null,
        };
        if ($request->filled('min')) {
            $query->where('price', '>=', (int) $request->query('min') * 100);
        }
        if ($request->filled('max')) {
            $query->where('price', '<=', (int) $request->query('max') * 100);
        }

        $total = (clone $query)->count();

        match ($request->query('sort')) {
            'newest' => $query->reorder()->orderByDesc('id'),
            'name' => $query->reorder()->orderByRaw('LOWER(name)'),
            'price_low' => $query->reorder()->orderBy('price')->orderBy('id'),
            'price_high' => $query->reorder()->orderByDesc('price')->orderBy('id'),
            default => $query->reorder()->orderBy(\App\Models\Site::PRODUCT_SORT)->orderBy('id'),
        };

        $rows = $query->skip((int) $request->query('offset', 0))->take((int) $request->query('limit', 60))->get();
        // Picked products come back in the order they were picked.
        if ($ids !== []) {
            $rows = $rows->sortBy(fn (SiteProduct $p) => array_search($p->id, $ids, true))->values();
        }

        // The plain query underneath, so only the category and its count are asked for.
        $categoryList = $visible()->getQuery()->reorder()->whereNotNull('category')->where('category', '!=', '')
            ->selectRaw('category as name, COUNT(*) as count')->groupBy('category')->orderBy('category')->get()
            ->map(fn ($row) => ['name' => $row->name, 'count' => (int) $row->count])->values();


        return [
            'data' => $rows->map(fn (SiteProduct $product) => $product->present())->values()->all(),
            'total' => $total,
            'all' => $visible()->count(),
            'categories' => $categoryList,
        ];
    }
}
