<?php

namespace App\Http\Controllers\Api;

use App\Models\Listing;
use App\Models\Site;
use App\Models\SiteProduct;
use App\Support\ProductLibrary;
use App\Support\SiteUnits;
use App\Support\Team;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Studio's Products page: everything the account sells, in one list. That is the products on its websites, products
 * not on a website yet, and its marketplace ads. Adding and changing work as they do on a website (see the parent).
 */
class LibraryProductController extends SiteProductController
{
    /**
     * GET /api/me/products   ?page &q &show=website|market|sold_out
     * Newest first. Ads are the owner's own, so a team member sees products only.
     */
    public function index(Request $request): JsonResponse
    {
        $request->validate([
            'page' => ['sometimes', 'integer', 'min:1'],
            'q' => ['sometimes', 'nullable', 'string', 'max:80'],
            'show' => ['sometimes', 'nullable', 'in:website,market,sold_out'],
        ]);
        $user = $request->user();
        $show = (string) $request->query('show', '');
        $like = ($q = trim((string) $request->query('q', ''))) === '' ? null : '%'.mb_strtolower($q).'%';
        $withAds = Team::acting() === null;

        $soldOut = fn ($query) => $query->where('track_stock', true)->whereRaw('COALESCE(stock, 0) < min_quantity')->whereDoesntHave('options');
        $products = function () use ($user, $like) {
            $query = DB::table('site_products')->where('user_id', $user->id);
            if ($like !== null) {
                $query->where(fn ($w) => $w->whereRaw('LOWER(name) LIKE ?', [$like])->orWhereRaw('LOWER(COALESCE(category, \'\')) LIKE ?', [$like]));
            }

            return $query;
        };
        // An ad made from a product is shown on that product's line, not as a line of its own.
        $ownAds = fn () => Listing::query()->where('user_id', $user->id)->where('status', '!=', 'removed')
            ->where(fn ($w) => $w->whereNull('site_product_id')->orWhereNotIn('site_product_id', SiteProduct::query()->where('user_id', $user->id)->select('id')));
        $ads = function () use ($ownAds, $like) {
            $query = $ownAds();
            if ($like !== null) {
                $query->whereRaw('LOWER(title) LIKE ?', [$like]);
            }

            return $query;
        };

        $parts = [];
        // Ads are the owner's, so a team member's "In marketplace" list is empty.
        if ($show !== 'market' || $withAds) {
            $query = $products();
            if ($show === 'market') {
                $query->whereIn('id', Listing::query()->where('user_id', $user->id)->whereNotNull('site_product_id')->select('site_product_id'));
            }
            if ($show === 'website') {
                $query->whereExists(fn ($w) => $w->from('site_product_placements')->whereColumn('site_product_placements.site_product_id', 'site_products.id'));
            }
            if ($show === 'sold_out') {
                $query->whereIn('id', $soldOut(SiteProduct::query()->where('user_id', $user->id))->select('id'));
            }
            $parts[] = $query->selectRaw("'product' as kind, CAST(id AS VARCHAR(26)) as ref, created_at");
        }
        if ($withAds && $show !== 'website') {
            $query = $ads();
            if ($show === 'sold_out') {
                $query->where('status', 'sold');
            }
            $parts[] = $query->toBase()->selectRaw("'ad' as kind, CAST(id AS VARCHAR(26)) as ref, created_at");
        }

        $rows = collect();
        $total = 0;
        $page = (int) $request->query('page', 1);
        if ($parts !== []) {
            $union = array_shift($parts);
            foreach ($parts as $part) {
                $union->unionAll($part);
            }
            $found = DB::query()->fromSub($union, 'mine')->orderByDesc('created_at')->orderByDesc('ref')->paginate(self::PER_PAGE, ['*'], 'page', $page);
            $rows = collect($found->items());
            $total = $found->total();
        }

        $mine = SiteProduct::query()->where('user_id', $user->id)->whereKey($rows->where('kind', 'product')->pluck('ref')->all())->with('sites:id,title')->get()->keyBy('id');
        $listed = Listing::query()->where('user_id', $user->id)->whereKey($rows->where('kind', 'ad')->pluck('ref')->all())->with('coverPhoto')->get()->keyBy('id');
        $states = Listing::query()->where('user_id', $user->id)->whereIn('site_product_id', $mine->keys()->all())->oldest()->get(['site_product_id', 'status'])
            ->mapWithKeys(fn (Listing $l) => [$l->site_product_id => $l->status->value]);

        $data = $rows->map(function (object $row) use ($mine, $listed, $states) {
            if ($row->kind === 'ad') {
                $ad = $listed[$row->ref] ?? null;

                return $ad ? [
                    'kind' => 'ad',
                    'id' => $ad->id,
                    'name' => $ad->title,
                    'price' => $ad->price,
                    'photo' => $ad->coverPhoto?->url,
                    'stock' => $ad->status->value === 'sold' ? 0 : $ad->quantity,
                    'sold_out' => $ad->status->value === 'sold',
                    'websites' => [],
                    'market' => $ad->status->value,
                ] : null;
            }
            $product = $mine[(int) $row->ref] ?? null;
            if (! $product) {
                return null;
            }
            $full = $product->present(owner: true);

            return [
                'kind' => 'product',
                'id' => $product->id,
                'name' => $product->name,
                'price' => $product->price,
                'photo' => $full['photos'][0]['url'] ?? null,
                'stock' => $product->track_stock && $full['options'] === [] ? (float) ($product->stock ?? 0) : null,
                'sold_out' => ! $full['in_stock'],
                'websites' => $product->sites->map(fn (Site $site) => $site->title ?: 'Untitled website')->values()->all(),
                'market' => $states[$product->id] ?? null,
                'product' => $full,
            ];
        })->filter()->values();

        $categories = $this->scope($request)->products()->reorder()->whereNotNull('category')->where('category', '!=', '')
            ->distinct()->orderBy('category')->pluck('category');

        return response()->json([
            'data' => $data,
            'meta' => ['total' => $total, 'page' => $page, 'last_page' => max(1, (int) ceil($total / self::PER_PAGE))],
            'counts' => [
                'all' => $this->scope($request)->products()->count() + ($withAds ? $ownAds()->count() : 0),
            ],
            'categories' => $categories,
            'units' => SiteUnits::options(),
        ]);
    }

    /** GET /api/me/products/{id} : one product with everything the editor needs. */
    public function show(Request $request, int $id): JsonResponse
    {
        return response()->json(['data' => $this->myProduct($this->scope($request), $id)->present(owner: true)]);
    }

    protected function scope(Request $request): ProductLibrary
    {
        return new ProductLibrary($request->user());
    }

    protected function mySite(Request $request): Site|ProductLibrary
    {
        return $this->scope($request);
    }
}
