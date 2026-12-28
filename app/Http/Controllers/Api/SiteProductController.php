<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Shop;
use App\Models\Site;
use App\Enums\ListingStatus;
use App\Models\Listing;
use App\Models\SiteProduct;
use App\Services\Listings\ProductMarket;
use App\Models\SiteProductOption;
use App\Support\ImageStore;
use App\Support\ProductLibrary;
use App\Support\SiteUnits;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * The owner's products. Money coming in is in naira (like the forms); everything going out is in kobo.
 *
 *   GET    /api/me/site/products
 *   POST   /api/me/site/products              { name, description?, price_naira, compare_at_price_naira?, unit?, min_quantity?,
 *                                               quantity_step?, track_stock?, stock?, is_visible?, options?: [{ name, kind, values: [{ label, swatch? }] }] }
 *   PATCH  /api/me/site/products/{id}         the same fields, without options
 *   PUT    /api/me/site/products/{id}/options { options: [...] }   replaces the options and rebuilds every variant (their stock and prices start again)
 *   PATCH  /api/me/site/products/{id}/variants/{variant}   { price_naira? (null = the product's price), stock?, sku?, is_visible? }
 *   POST   /api/me/site/products/{id}/photos  multipart photos[]   (up to 8 per product)
 *   PATCH  /api/me/site/products/{id}/photos  { keep: [paths in the order wanted] }
 *   POST   /api/me/site/products/order        { ids[] }
 *   DELETE /api/me/site/products/{id}
 */
class SiteProductController extends Controller
{
    public const MAX_PRODUCTS = 5000;

    /** Products per page in the owner's list, and the most a single page may hold. */
    public const PER_PAGE = 25;

    public const MAX_PER_PAGE = 100;

    /** The most products one bulk action may change at once. */
    public const MAX_BULK = 200;

    public const MAX_PHOTOS = 8;

    public const MAX_OPTIONS = 3;

    public const MAX_VARIANTS = 100;

    /**
     * GET /api/me/site/products   ?page &per_page &q &category &status &sort &ids &with_choices
     *
     * One page of the owner's products, so a shop with thousands stays quick. `category` is a name, or "-" for the ones
     * with none. `status` is visible, hidden or sold_out. `sort` is arranged (the owner's order), newest, name,
     * price_low or price_high. `ids` is a comma list (the ones a section has picked); `with_choices` keeps only
     * products that have choice groups (to copy from). The counts and categories always cover the whole shop.
     */
    public function index(Request $request): JsonResponse
    {
        $site = $this->mySite($request);
        $request->validate([
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:'.self::MAX_PER_PAGE],
            'q' => ['sometimes', 'nullable', 'string', 'max:80'],
            'category' => ['sometimes', 'nullable', 'string', 'max:40'],
            'status' => ['sometimes', 'nullable', 'in:visible,hidden,sold_out'],
            'sort' => ['sometimes', 'nullable', 'in:arranged,newest,name,price_low,price_high'],
            'ids' => ['sometimes', 'nullable', 'string', 'max:2000'],
        ]);

        $query = $site->products();

        if (($q = trim((string) $request->query('q', ''))) !== '') {
            $like = '%'.mb_strtolower($q).'%';
            $query->where(fn ($w) => $w->whereRaw('LOWER(name) LIKE ?', [$like])->orWhereRaw('LOWER(COALESCE(category, \'\')) LIKE ?', [$like]));
        }
        if (($category = (string) $request->query('category', '')) !== '') {
            $category === '-' ? $query->where(fn ($w) => $w->whereNull('category')->orWhere('category', '')) : $query->where('category', $category);
        }
        match ($request->query('status')) {
            'visible' => $query->where('is_visible', true),
            'hidden' => $query->where('is_visible', false),
            'sold_out' => $query->where('track_stock', true)->whereColumn('stock', '<', 'min_quantity'),
            default => null,
        };
        if (($ids = (string) $request->query('ids', '')) !== '') {
            $query->whereIn('id', array_slice(array_filter(array_map('intval', explode(',', $ids))), 0, 100));
        }
        if ($request->boolean('with_choices')) {
            $query->whereHas('choiceGroups');
        }

        match ($request->query('sort')) {
            'newest' => $query->reorder()->orderByDesc('id'),
            'name' => $query->reorder()->orderByRaw('LOWER(name)'),
            'price_low' => $query->reorder()->orderBy('price')->orderBy('id'),
            'price_high' => $query->reorder()->orderByDesc('price')->orderBy('id'),
            default => $query->reorder()->orderBy($this->sortColumn($site))->orderBy('id'),
        };

        $page = $query->paginate((int) $request->query('per_page', self::PER_PAGE));

        $all = $site->products();
        $categories = (clone $all)->getQuery()->reorder()->whereNotNull('category')->where('category', '!=', '')
            ->selectRaw('category as name, COUNT(*) as count')->groupBy('category')->orderBy('category')->get()
            ->map(fn ($row) => ['name' => $row->name, 'count' => (int) $row->count])->values();

        return response()->json([
            'data' => $page->getCollection()->map(fn (SiteProduct $product) => $product->present(owner: true))->values(),
            'meta' => ['total' => $page->total(), 'page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'per_page' => $page->perPage()],
            'counts' => [
                'all' => (clone $all)->count(),
                'visible' => (clone $all)->where('is_visible', true)->count(),
                'hidden' => (clone $all)->where('is_visible', false)->count(),
                'sold_out' => (clone $all)->where('track_stock', true)->whereColumn('stock', '<', 'min_quantity')->count(),
                'no_category' => (clone $all)->where(fn ($w) => $w->whereNull('category')->orWhere('category', ''))->count(),
            ],
            'categories' => $categories,
            'units' => SiteUnits::options(),
            'max' => self::MAX_PRODUCTS,
        ]);
    }

    /** GET /api/me/site/store-products : what visitors would see (visible products), sliced, for the editor's preview. */
    public function storeSlice(Request $request): JsonResponse
    {
        return response()->json(\App\Support\SiteProductSlice::run($this->mySite($request), $request));
    }

    /**
     * POST /api/me/site/products/bulk   { ids: [..up to 200], action: show|hide|delete|feature|unfeature|top|category, category? }
     * One change for many products at once. Only the owner's own products are touched.
     */
    public function bulk(Request $request): JsonResponse
    {
        $site = $this->mySite($request);
        $data = $request->validate([
            'ids' => ['required', 'array', 'min:1', 'max:'.self::MAX_BULK],
            'ids.*' => ['integer'],
            'action' => ['required', 'in:show,hide,delete,remove,feature,unfeature,top,category'],
            'category' => ['nullable', 'string', 'max:40'],
        ]);

        $products = $site->products()->whereIn('id', array_map('intval', $data['ids']))->get();
        $changed = $products->count();

        DB::transaction(function () use ($site, $products, $data) {
            $ids = $products->pluck('id')->all();
            switch ($data['action']) {
                case 'show':
                    SiteProduct::query()->whereKey($ids)->update(['is_visible' => true]);
                    break;
                case 'hide':
                    SiteProduct::query()->whereKey($ids)->update(['is_visible' => false]);
                    break;
                case 'feature':
                    SiteProduct::query()->whereKey($ids)->update(['is_featured' => true]);
                    break;
                case 'unfeature':
                    SiteProduct::query()->whereKey($ids)->update(['is_featured' => false]);
                    break;
                case 'category':
                    $name = trim((string) ($data['category'] ?? ''));
                    SiteProduct::query()->whereKey($ids)->update(['category' => $name === '' ? null : $name]);
                    break;
                case 'top':
                    // They go first, in the order they were listed; everything else keeps its order after them.
                    $all = $site->products()->reorder()->orderBy($this->sortColumn($site))->orderBy('id')->pluck('site_products.id')->all();
                    $first = array_values(array_intersect($all, $ids));
                    $rest = array_values(array_diff($all, $ids));
                    foreach (array_merge($first, $rest) as $position => $id) {
                        $this->place($site, $id, $position);
                    }
                    break;
                case 'remove':
                    // Off this website only; they stay in the owner's list.
                    if ($site instanceof Site) {
                        $site->products()->detach($ids);
                    }
                    break;
                case 'delete':
                    foreach ($products as $product) {
                        Storage::disk(ImageStore::disk())->delete($product->photos ?? []);
                        $product->delete();
                    }
                    break;
            }
        });

        $site->touch();

        return response()->json(['changed' => $changed, 'message' => $changed === 1 ? '1 product updated.' : "{$changed} products updated."]);
    }

    public function store(Request $request): JsonResponse
    {
        $site = $this->mySite($request);
        if ($site->products()->count() >= self::MAX_PRODUCTS) {
            throw ValidationException::withMessages(['name' => 'You can have up to '.self::MAX_PRODUCTS.' products.']);
        }

        $data = $this->validated($request, creating: true);
        $options = $data['options'] ?? [];
        unset($data['options']);

        $product = DB::transaction(function () use ($site, $data, $options) {
            $product = new SiteProduct($this->columns($data));
            if (! array_key_exists('min_quantity', $data) && ! array_key_exists('quantity_step', $data)) {
                $product->applyUnitDefaults();
            }
            $product->slug = $this->freeSlug($site, Str::slug($data['name']) ?: 'product');
            $product->position = (int) $site->products()->max($this->sortColumn($site)) + 1;
            $product->user_id = $site instanceof Site ? $site->user_id : $site->userId();
            $product->save();
            if ($site instanceof Site) {
                $site->products()->attach($product->id, ['sort' => $product->position]);
            }
            $this->replaceOptions($product, $options);

            return $product;
        });
        $site->touch();

        return response()->json(['data' => $product->fresh()->present(owner: true), 'message' => 'Product added.'], 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $site = $this->mySite($request);
        $product = $this->myProduct($site, $id);

        $data = $this->validated($request, creating: false);
        $product->fill($this->columns($data));
        if (isset($data['unit']) && ! array_key_exists('min_quantity', $data) && ! array_key_exists('quantity_step', $data) && $product->isDirty('unit')) {
            $product->applyUnitDefaults();
        }
        $listed = $this->listed($product);
        if ($listed) {
            $this->keepListable($product, $listed);
        }
        $changed = $product->isDirty(['name', 'description', 'price']);
        $product->save();
        if ($listed && $changed) {
            app(ProductMarket::class)->follow($product);
        }
        $site->touch();

        return response()->json(['data' => $product->fresh()->present(owner: true)]);
    }

    public function options(Request $request, int $id): JsonResponse
    {
        $site = $this->mySite($request);
        $product = $this->myProduct($site, $id);

        $request->validate(['options' => ['present', 'array', 'max:'.self::MAX_OPTIONS], ...$this->optionRules()]);
        $this->noChoicesWhenListed($product, $request->input('options'));
        DB::transaction(fn () => $this->replaceOptions($product, $request->input('options')));
        $site->touch();

        return response()->json(['data' => $product->fresh()->present(owner: true)]);
    }

    /**
     * PUT /api/me/site/products/{id}/sizes   { sizes: [{ label, stock }] }
     * The sizes this product comes in and how many of each. An empty list takes the sizes off.
     */
    public function sizes(Request $request, int $id): JsonResponse
    {
        $site = $this->mySite($request);
        $product = $this->myProduct($site, $id);

        $request->validate([
            'sizes' => ['present', 'array', 'max:20'],
            'sizes.*.label' => ['required', 'string', 'max:12', 'distinct:ignore_case'],
            'sizes.*.stock' => ['required', 'integer', 'min:0', 'max:9999'],
        ], [
            'sizes.*.label.distinct' => 'Each size should be there once.',
            'sizes.*.stock.required' => 'Say how many you have of each size.',
        ]);
        if ($product->options()->exists() && ! ProductMarket::sized($product)) {
            throw ValidationException::withMessages(['sizes' => 'This product already has other options, so sizes can\'t be set here.']);
        }
        $wanted = collect($request->input('sizes'))->mapWithKeys(fn (array $row) => [trim($row['label']) => (int) $row['stock']]);
        $listed = $this->listed($product);
        if ($listed) {
            $have = $product->options()->first()?->values()->pluck('label')->all() ?? [];
            if (array_diff($have, $wanted->keys()->all()) || array_diff($wanted->keys()->all(), $have)) {
                $this->notWhileBuying($listed);
            }
        }

        DB::transaction(function () use ($product, $wanted) {
            SiteProduct::query()->whereKey($product->id)->lockForUpdate()->first();
            if ($wanted->isEmpty()) {
                $total = ProductMarket::total($product);
                $product->options()->delete();
                $product->variants()->delete();
                $product->forceFill(['stock' => $total])->saveQuietly();

                return;
            }
            $option = $product->options()->first() ?? $product->options()->create(['name' => 'Size', 'kind' => 'size', 'position' => 0]);
            $option->values()->whereNotIn('label', $wanted->keys()->all())->delete();
            $position = 0;
            foreach ($wanted as $label => $stock) {
                $option->values()->updateOrCreate(['label' => (string) $label], ['position' => $position++]);
            }
            $product->makeVariants();
            $values = $option->values()->pluck('id', 'label');
            foreach ($wanted as $label => $stock) {
                $product->variants()->where('combination', (string) $values[$label])->first()?->forceFill(['stock' => $stock, 'is_visible' => true])->saveQuietly();
            }
            $product->forceFill(['track_stock' => true])->saveQuietly();
        });
        ProductMarket::stockChanged($product->refresh());
        $site->touch();

        return response()->json(['data' => $product->fresh()->present(owner: true)]);
    }

    /**
     * PUT /api/me/site/products/{id}/choices   { groups: [{ id?, name, required?, multiple?, min_picks?, max_picks?,
     *   choices: [{ id?, name, price_delta_naira?, is_available?, is_default? }] }] }
     * Replaces the item's choices. Groups and choices that keep their id keep it, so baskets that hold them stay valid.
     */
    public function choices(Request $request, int $id): JsonResponse
    {
        $site = $this->mySite($request);
        $product = $this->myProduct($site, $id);

        $request->validate([
            'groups' => ['present', 'array', 'max:8'],
            'groups.*.id' => ['nullable', 'integer'],
            'groups.*.name' => ['required', 'string', 'max:60'],
            'groups.*.required' => ['boolean'],
            'groups.*.multiple' => ['boolean'],
            'groups.*.min_picks' => ['nullable', 'integer', 'min:0', 'max:30'],
            'groups.*.max_picks' => ['nullable', 'integer', 'min:1', 'max:30'],
            'groups.*.choices' => ['required', 'array', 'min:1', 'max:30'],
            'groups.*.choices.*.id' => ['nullable', 'integer'],
            'groups.*.choices.*.name' => ['required', 'string', 'max:60'],
            'groups.*.choices.*.price_delta_naira' => ['nullable', 'integer', 'min:-1000000', 'max:1000000'],
            'groups.*.choices.*.is_available' => ['boolean'],
            'groups.*.choices.*.is_default' => ['boolean'],
        ], [
            'groups.*.choices.required' => 'Give each group at least one choice.',
            'groups.*.name.required' => 'Name each group, for example Protein or Extras.',
        ]);

        $this->noChoicesWhenListed($product, $request->input('groups'));

        foreach ($request->input('groups') as $i => $group) {
            if (($group['multiple'] ?? false) && isset($group['max_picks'], $group['min_picks']) && $group['max_picks'] < $group['min_picks']) {
                throw ValidationException::withMessages(["groups.$i.max_picks" => 'The most can\'t be less than the least.']);
            }
        }

        DB::transaction(function () use ($product, $request) {
            $keepGroups = [];
            foreach (array_values($request->input('groups')) as $gi => $row) {
                $required = (bool) ($row['required'] ?? false);
                $multiple = (bool) ($row['multiple'] ?? false);
                $columns = [
                    'name' => trim($row['name']),
                    'required' => $required,
                    'multiple' => $multiple,
                    'min_picks' => $multiple ? max($required ? 1 : 0, (int) ($row['min_picks'] ?? 0)) : ($required ? 1 : 0),
                    'max_picks' => $multiple ? ($row['max_picks'] ?? null) : null,
                    'position' => $gi,
                ];
                $group = isset($row['id']) ? $product->choiceGroups()->whereKey($row['id'])->first() : null;
                $group ? $group->update($columns) : $group = $product->choiceGroups()->create($columns);
                $keepGroups[] = $group->id;

                $keepChoices = [];
                $defaults = 0;
                foreach (array_values($row['choices']) as $ci => $choice) {
                    $isDefault = (bool) ($choice['is_default'] ?? false) && ($multiple || $defaults === 0);
                    $defaults += $isDefault ? 1 : 0;
                    $cols = [
                        'name' => trim($choice['name']),
                        'price_delta' => ((int) ($choice['price_delta_naira'] ?? 0)) * 100,
                        'is_available' => (bool) ($choice['is_available'] ?? true),
                        'is_default' => $isDefault,
                        'position' => $ci,
                    ];
                    $model = isset($choice['id']) ? $group->choices()->whereKey($choice['id'])->first() : null;
                    $model ? $model->update($cols) : $model = $group->choices()->create($cols);
                    $keepChoices[] = $model->id;
                }
                $group->choices()->whereNotIn('id', $keepChoices)->delete();
            }
            $product->choiceGroups()->whereNotIn('id', $keepGroups)->delete();
        });
        $site->touch();

        return response()->json(['data' => $product->fresh()->present(owner: true)]);
    }

    public function variant(Request $request, int $id, int $variantId): JsonResponse
    {
        $site = $this->mySite($request);
        $product = $this->myProduct($site, $id);
        $variant = $product->variants()->whereKey($variantId)->firstOrFail();

        $data = $request->validate([
            'price_naira' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:100000000'],
            'stock' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:1000000'],
            'sku' => ['sometimes', 'nullable', 'string', 'max:40'],
            'is_visible' => ['sometimes', 'boolean'],
        ]);

        if (($data['price_naira'] ?? null) !== null && $this->listed($product)) {
            throw ValidationException::withMessages(['price_naira' => 'It is in the marketplace, where all sizes cost the same.']);
        }
        if (array_key_exists('price_naira', $data)) {
            $variant->price = $data['price_naira'] === null ? null : $data['price_naira'] * 100;
        }
        foreach (['stock', 'sku', 'is_visible'] as $field) {
            if (array_key_exists($field, $data)) {
                $variant->{$field} = $data[$field];
            }
        }
        $variant->save();
        $site->touch();

        return response()->json(['data' => $product->fresh()->present(owner: true)]);
    }

    public function addPhotos(Request $request, int $id): JsonResponse
    {
        $site = $this->mySite($request);
        $product = $this->myProduct($site, $id);

        $request->validate([
            'photos' => ['required', 'array', 'min:1', 'max:'.self::MAX_PHOTOS],
            'photos.*' => ['image', 'max:8192'],
        ], ['photos.*.image' => 'Photos must be pictures (JPG, PNG or WebP).', 'photos.*.max' => 'Each photo can be up to 8 MB.']);

        $this->notWhileBuying($this->listed($product));
        $paths = $product->photos ?? [];
        if (count($paths) + count($request->file('photos')) > self::MAX_PHOTOS) {
            throw ValidationException::withMessages(['photos' => 'A product can have up to '.self::MAX_PHOTOS.' photos.']);
        }
        foreach ($request->file('photos') as $file) {
            $paths[] = ImageStore::store($file, $site instanceof Site ? "sites/{$site->id}/products" : "products/{$site->userId()}")['path'];
        }
        $product->update(['photos' => $paths]);
        app(ProductMarket::class)->follow($product);
        $site->touch();

        return response()->json(['data' => $product->fresh()->present(owner: true)], 201);
    }

    public function keepPhotos(Request $request, int $id): JsonResponse
    {
        $site = $this->mySite($request);
        $product = $this->myProduct($site, $id);

        $request->validate(['keep' => ['present', 'array', 'max:'.self::MAX_PHOTOS], 'keep.*' => ['string']]);
        $current = $product->photos ?? [];
        $keep = collect($request->input('keep'))->filter(fn ($path) => in_array($path, $current, true))->unique()->values()->all();

        if ($listed = $this->listed($product)) {
            $this->notWhileBuying($listed);
            if ($keep === []) {
                throw ValidationException::withMessages(['keep' => 'It is in the marketplace, so it needs at least one photo.']);
            }
        }
        Storage::disk(ImageStore::disk())->delete(array_values(array_diff($current, $keep)));
        $product->update(['photos' => $keep]);
        app(ProductMarket::class)->follow($product);
        $site->touch();

        return response()->json(['data' => $product->fresh()->present(owner: true)]);
    }

    public function order(Request $request): JsonResponse
    {
        $site = $this->mySite($request);
        $request->validate(['ids' => ['required', 'array', 'max:'.self::MAX_PRODUCTS], 'ids.*' => ['integer']]);
        $ids = array_map('intval', $request->input('ids'));

        $mine = $site->products()->pluck('site_products.id')->all();
        sort($mine);
        $given = $ids;
        sort($given);
        if ($given !== $mine) {
            throw ValidationException::withMessages(['ids' => 'The list must have each product exactly once.']);
        }
        foreach ($ids as $position => $id) {
            $this->place($site, $id, $position);
        }

        return response()->json(['data' => $site->products()->get()->map(fn (SiteProduct $product) => $product->present(owner: true))->values()]);
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        $site = $this->mySite($request);
        $product = $this->myProduct($site, $id);

        Storage::disk(ImageStore::disk())->delete($product->photos ?? []);
        $product->delete();
        $site->touch();

        return response()->json(['message' => 'Product removed.']);
    }

    /**
     * GET /api/me/site/products/mine   ?page &q : everything the owner has, to pick from for this website.
     * "here" marks what is already on it.
     */
    public function mine(Request $request): JsonResponse
    {
        $site = $this->mySite($request);
        $request->validate(['page' => ['sometimes', 'integer', 'min:1'], 'q' => ['sometimes', 'nullable', 'string', 'max:80']]);

        $query = SiteProduct::query()->where('user_id', $site->user_id)->with('sites:id,title');
        if (($q = trim((string) $request->query('q', ''))) !== '') {
            $query->whereRaw('LOWER(name) LIKE ?', ['%'.mb_strtolower($q).'%']);
        }
        $page = $query->orderByDesc('id')->paginate(self::PER_PAGE);

        return response()->json([
            'data' => $page->getCollection()->map(function (SiteProduct $product) use ($site) {
                $full = $product->present(owner: true);

                return [
                    'id' => $product->id,
                    'name' => $product->name,
                    'price' => $product->price,
                    'photo' => $full['photos'][0]['url'] ?? null,
                    'stock' => $product->track_stock && $full['options'] === [] ? (float) ($product->stock ?? 0) : null,
                    'sold_out' => ! $full['in_stock'],
                    'here' => $product->sites->contains('id', $site->id),
                    'websites' => $product->sites->where('id', '!=', $site->id)->map(fn (Site $other) => $other->title ?: 'Untitled website')->values()->all(),
                ];
            })->values(),
            'meta' => ['total' => $page->total(), 'page' => $page->currentPage(), 'last_page' => $page->lastPage()],
        ]);
    }

    /** POST /api/me/site/products/add { ids[] } : put some of the owner's products on this website. */
    public function add(Request $request): JsonResponse
    {
        $site = $this->mySite($request);
        $data = $request->validate(['ids' => ['required', 'array', 'min:1', 'max:'.self::MAX_BULK], 'ids.*' => ['integer']]);

        $products = SiteProduct::query()->where('user_id', $site->user_id)->whereKey(array_map('intval', $data['ids']))
            ->whereDoesntHave('sites', fn ($w) => $w->whereKey($site->id))->orderBy('id')->get();
        if ($site->products()->count() + $products->count() > self::MAX_PRODUCTS) {
            throw ValidationException::withMessages(['ids' => 'A website can have up to '.self::MAX_PRODUCTS.' products.']);
        }

        DB::transaction(function () use ($site, $products) {
            $sort = (int) $site->products()->max(Site::PRODUCT_SORT);
            foreach ($products as $product) {
                // Two products on one website can't share an address.
                if ($site->products()->where('slug', $product->slug)->exists()) {
                    $product->update(['slug' => $this->freeSlug($site, $product->slug)]);
                }
                $site->products()->attach($product->id, ['sort' => ++$sort]);
            }
        });
        $site->touch();
        $added = $products->count();

        return response()->json(['added' => $added, 'message' => $added === 1 ? '1 product added.' : "{$added} products added."]);
    }

    /** POST /api/me/site/products/{id}/remove : take it off this website. It stays in the owner's list. */
    public function remove(Request $request, int $id): JsonResponse
    {
        $site = $this->mySite($request);
        $product = $this->myProduct($site, $id);
        $site->products()->detach($product->id);
        $site->touch();

        return response()->json(['message' => 'Removed from this website.']);
    }

    /* --------------------------------- helpers -------------------------------- */

    private function listed(SiteProduct $product): ?Listing
    {
        $listing = ProductMarket::listingFor($product);

        return $listing && $listing->status !== ListingStatus::Removed ? $listing : null;
    }

    /** An ad's words, price and photos stay as they are while someone is paying for it, or waiting to receive it. */
    private function notWhileBuying(?Listing $listing): void
    {
        if ($listing && ProductMarket::busy($listing)) {
            throw ValidationException::withMessages(['name' => 'Someone is buying this item in the marketplace. You can change it when that order is finished.']);
        }
    }

    /** What a product must still have while it is in the marketplace. */
    private function keepListable(SiteProduct $product, Listing $listing): void
    {
        if ($product->isDirty(['name', 'description', 'price'])) {
            $this->notWhileBuying($listing);
        }
        $problem = match (true) {
            ! $product->track_stock => 'keep counting the stock',
            (float) $product->min_quantity !== 1.0 || (float) $product->quantity_step !== 1.0 => 'keep it sold in whole numbers',
            (int) $product->lead_days > 0 => 'have no notice days',
            $product->isDirty('name') && mb_strlen(trim($product->name)) < 5 => 'have a name of 5 letters or more',
            $product->isDirty('description') && mb_strlen(trim((string) $product->description)) < 20 => 'have 20 letters or more in "About it"',
            $product->isDirty('price') && $product->price < 10000 => 'cost ₦100 or more',
            default => null,
        };
        if ($problem) {
            throw ValidationException::withMessages(['name' => "It is in the marketplace, so it must {$problem}. Switch that off first to change this."]);
        }
    }

    private function noChoicesWhenListed(SiteProduct $product, array $rows): void
    {
        if ($rows !== [] && $this->listed($product)) {
            throw ValidationException::withMessages(['options' => 'Switch off "Sell in the marketplace" first. The marketplace takes one set of sizes only.']);
        }
    }

    private function sortColumn(Site|ProductLibrary $site): string
    {
        return $site instanceof Site ? Site::PRODUCT_SORT : 'position';
    }

    private function place(Site|ProductLibrary $site, int $id, int $at): void
    {
        $site instanceof Site
            ? $site->products()->updateExistingPivot($id, ['sort' => $at])
            : $site->products()->whereKey($id)->update(['position' => $at]);
    }

    private function validated(Request $request, bool $creating): array
    {
        $required = $creating ? 'required' : 'sometimes';

        $data = $request->validate([
            'name' => [$required, 'string', 'max:120'],
            'description' => ['sometimes', 'nullable', 'string', 'max:3000'],
            'category' => ['sometimes', 'nullable', 'string', 'max:40'],
            'price_naira' => [$required, 'integer', 'min:1', 'max:100000000'],
            'compare_at_price_naira' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:100000000'],
            'unit' => ['sometimes', Rule::in(array_keys(SiteUnits::UNITS))],
            'min_quantity' => ['sometimes', 'numeric', 'gt:0', 'max:100000'],
            'quantity_step' => ['sometimes', 'numeric', 'gt:0', 'max:100000'],
            'track_stock' => ['sometimes', 'boolean'],
            'stock' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:1000000'],
            'is_visible' => ['sometimes', 'boolean'],
            'is_featured' => ['sometimes', 'boolean'],
            'lead_days' => ['sometimes', 'integer', 'min:0', 'max:30'],
            'note_label' => ['sometimes', 'nullable', 'string', 'max:40'],
            ...($creating ? ['options' => ['sometimes', 'array', 'max:'.self::MAX_OPTIONS], ...$this->optionRules()] : []),
        ], [
            'price_naira.min' => 'Give the price in naira, at least ₦1.',
            'min_quantity.gt' => 'The least a customer can buy must be more than zero.',
            'quantity_step.gt' => 'The step must be more than zero.',
        ]);

        if (isset($data['compare_at_price_naira'], $data['price_naira']) && $data['compare_at_price_naira'] <= $data['price_naira']) {
            throw ValidationException::withMessages(['compare_at_price_naira' => 'The "was" price must be more than the price.']);
        }

        return $data;
    }

    private function optionRules(): array
    {
        return [
            'options.*.name' => ['required', 'string', 'max:40'],
            'options.*.kind' => ['required', Rule::in(SiteProductOption::KINDS)],
            'options.*.values' => ['required', 'array', 'min:1', 'max:20'],
            'options.*.values.*.label' => ['required', 'string', 'max:40'],
            'options.*.values.*.swatch' => ['nullable', 'string', 'regex:/^#[0-9A-Fa-f]{6}$/'],
        ];
    }

    /** Naira in the request become kobo in the table; the other fields pass straight through. */
    private function columns(array $data): array
    {
        $columns = collect($data)->only(['name', 'description', 'category', 'unit', 'min_quantity', 'quantity_step', 'track_stock', 'stock', 'is_visible', 'is_featured', 'lead_days'])->all();
        if (array_key_exists('note_label', $data)) {
            $columns['note_label'] = trim((string) $data['note_label']) === '' ? null : trim((string) $data['note_label']);
        }
        if (array_key_exists('category', $data)) {
            $columns['category'] = trim((string) $data['category']) === '' ? null : trim((string) $data['category']);
        }
        if (array_key_exists('price_naira', $data)) {
            $columns['price'] = $data['price_naira'] * 100;
        }
        if (array_key_exists('compare_at_price_naira', $data)) {
            $columns['compare_at_price'] = $data['compare_at_price_naira'] === null ? null : $data['compare_at_price_naira'] * 100;
        }

        return $columns;
    }

    /** @param  array<int, array{name: string, kind: string, values: array<int, array{label: string, swatch?: ?string}>}>  $options */
    private function replaceOptions(SiteProduct $product, array $options): void
    {
        $combinations = array_product(array_map(fn (array $option) => count($option['values']), $options) ?: [1]);
        if ($combinations > self::MAX_VARIANTS) {
            throw ValidationException::withMessages(['options' => 'That makes '.$combinations.' combinations. The most is '.self::MAX_VARIANTS.'.']);
        }

        $product->options()->delete();
        $product->variants()->delete();

        foreach ($options as $option) {
            $values = [];
            foreach ($option['values'] as $value) {
                $swatch = $option['kind'] === 'colour' ? ($value['swatch'] ?? null) : null;
                // addOption reads a string key as the swatch colour.
                if ($swatch) {
                    $values[$value['label']] = $swatch;
                } else {
                    $values[] = $value['label'];
                }
            }
            $product->addOption($option['name'], $option['kind'], $values);
        }
    }

    protected function mySite(Request $request): Site|ProductLibrary
    {
        return \App\Support\OwnerSite::resolve($request);
    }

    protected function myProduct(Site|ProductLibrary $site, int $id): SiteProduct
    {
        return $site->products()->whereKey($id)->firstOrFail();
    }

    private function freeSlug(Site|ProductLibrary $site, string $slug): string
    {
        $candidate = $slug;
        $n = 2;
        // "order" is the address of the customer's order lookup page.
        while ($candidate === 'order' || $site->products()->where('slug', $candidate)->exists()) {
            $candidate = $slug.'-'.$n++;
        }

        return $candidate;
    }
}
