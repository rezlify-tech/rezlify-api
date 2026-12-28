<?php

namespace App\Models;

use App\Support\SiteUnits;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SiteProduct extends Model
{
    /** The same starting values the table has, so a product made in code behaves before it is reloaded. */
    protected $attributes = [
        'unit' => 'piece',
        'min_quantity' => 1,
        'quantity_step' => 1,
        'track_stock' => true,
        'is_visible' => true,
        'position' => 0,
    ];

    protected $fillable = [
        'name', 'slug', 'description', 'category', 'price', 'compare_at_price', 'unit', 'min_quantity', 'quantity_step',
        'track_stock', 'stock', 'photos', 'is_visible', 'is_featured', 'position', 'lead_days', 'note_label',
    ];

    /** A product that is also in the marketplace takes its ad with it. */
    protected static function booted(): void
    {
        static::saved(function (self $product) {
            if (! $product->wasRecentlyCreated && $product->wasChanged('stock')) {
                \App\Services\Listings\ProductMarket::stockChanged($product);
            }
        });
        static::deleting(fn (self $product) => app(\App\Services\Listings\ProductMarket::class)->withdraw($product));
    }

    protected function casts(): array
    {
        return [
            'price' => 'integer',
            'compare_at_price' => 'integer',
            'min_quantity' => 'float',
            'quantity_step' => 'float',
            'lead_days' => 'integer',
            'stock' => 'float',
            'track_stock' => 'boolean',
            'photos' => 'array',
            'is_visible' => 'boolean',
            'is_featured' => 'boolean',
        ];
    }

    /** Whose product it is. */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** The websites it is on. */
    public function sites(): BelongsToMany
    {
        return $this->belongsToMany(Site::class, 'site_product_placements')->using(SiteProductPlacement::class)->withPivot('sort');
    }

    public function options(): HasMany
    {
        return $this->hasMany(SiteProductOption::class)->orderBy('position');
    }

    public function variants(): HasMany
    {
        return $this->hasMany(SiteProductVariant::class);
    }

    public function choiceGroups(): HasMany
    {
        return $this->hasMany(SiteProductChoiceGroup::class)->orderBy('position');
    }

    /**
     * Adds an option (Size, Colour…) with its values, then makes every combination.
     * Values are labels, or label => swatch colour for a colour option.
     *
     * @param  array<int|string, string>  $values
     */
    public function addOption(string $name, string $kind, array $values): SiteProductOption
    {
        $option = $this->options()->create(['name' => $name, 'kind' => $kind, 'position' => $this->options()->count()]);

        $position = 0;
        foreach ($values as $key => $value) {
            $isSwatch = is_string($key);
            $option->values()->create([
                'label' => $isSwatch ? $key : $value,
                'swatch' => $isSwatch ? $value : null,
                'position' => $position++,
            ]);
        }

        $this->makeVariants();

        return $option;
    }

    /**
     * Makes a variant for every combination of option values that doesn't have one yet.
     * Existing variants keep their stock and price; combinations that no longer exist are removed.
     */
    public function makeVariants(): void
    {
        $groups = $this->options()->with('values')->get()
            ->map(fn (SiteProductOption $option) => $option->values->pluck('id')->all())
            ->filter()->values()->all();

        $combinations = $groups === [] ? [] : array_reduce(
            $groups,
            fn (array $carry, array $ids) => $carry === []
                ? array_map(fn ($id) => [$id], $ids)
                : collect($carry)->flatMap(fn (array $row) => array_map(fn ($id) => [...$row, $id], $ids))->all(),
            [],
        );

        $wanted = [];
        foreach ($combinations as $ids) {
            sort($ids);
            $key = implode('-', $ids);
            $wanted[$key] = $ids;
        }

        $this->variants()->whereNotIn('combination', array_map('strval', array_keys($wanted)))->delete();

        $have = $this->variants()->pluck('combination')->all();
        foreach ($wanted as $key => $ids) {
            // PHP turns a key like "12" (one option) into a number, so compare as text.
            $key = (string) $key;
            if (! in_array($key, $have, true)) {
                $this->variants()->create(['combination' => $key, 'value_ids' => $ids]);
            }
        }
    }

    /** The variant for the picked option values (any order), or null. */
    public function variantFor(array $valueIds): ?SiteProductVariant
    {
        $valueIds = array_map('intval', $valueIds);
        sort($valueIds);

        return $this->variants()->where('combination', implode('-', $valueIds))->where('is_visible', true)->first();
    }

    /** Price in kobo for one unit: the variant's own price if it has one. */
    public function unitPrice(?SiteProductVariant $variant = null): int
    {
        return $variant?->price ?? $this->price;
    }

    /** How much can still be sold; null when stock isn't tracked. */
    public function availableStock(?SiteProductVariant $variant = null): ?float
    {
        if (! $this->track_stock) {
            return null;
        }

        return $variant ? ($variant->stock ?? 0.0) : ($this->stock ?? 0.0);
    }

    /** Whether this amount can go in a basket: at least the minimum, in whole steps, and in stock. */
    public function acceptsQuantity(float $quantity, ?SiteProductVariant $variant = null): bool
    {
        if ($quantity < $this->min_quantity) {
            return false;
        }

        $step = $this->quantity_step > 0 ? $this->quantity_step : 1;
        $steps = ($quantity - $this->min_quantity) / $step;
        if (abs($steps - round($steps)) > 0.0001) {
            return false;
        }

        $available = $this->availableStock($variant);

        return $available === null || $quantity <= $available;
    }

    /**
     * What the website and the editor receive. Money is in kobo (price_naira is for the editor's form).
     * The owner also sees hidden variants and the stock figures; visitors only see what they can buy.
     */
    public function present(bool $owner = false): array
    {
        $disk = \Illuminate\Support\Facades\Storage::disk(\App\Support\ImageStore::disk());
        $options = $this->options()->with('values')->get();
        $variants = $this->variants()->orderBy('id')->get()->when(! $owner, fn ($all) => $all->where('is_visible', true))->values();

        return [
            'id' => $this->id,
            'name' => $this->name,
            'slug' => $this->slug,
            'description' => $this->description,
            'category' => $this->category,
            'featured' => (bool) $this->is_featured,
            'created_at' => $this->created_at?->toIso8601String(),
            'price' => $this->price,
            'price_naira' => intdiv($this->price, 100),
            'compare_at_price' => $this->compare_at_price,
            'unit' => $this->unit,
            'min_quantity' => $this->min_quantity,
            'quantity_step' => $this->quantity_step,
            'lead_days' => (int) $this->lead_days,
            'note_label' => $this->note_label,
            'photos' => collect($this->photos ?? [])->map(fn (string $path) => ['path' => $path, 'url' => $disk->url($path)])->all(),
            'in_stock' => $this->inStock($variants) && $this->choicesPossible(),
            'choice_groups' => $this->presentChoices(),
            'options' => $options->map(fn (SiteProductOption $option) => [
                'id' => $option->id,
                'name' => $option->name,
                'kind' => $option->kind,
                'values' => $option->values->map(fn (SiteProductOptionValue $value) => [
                    'id' => $value->id, 'label' => $value->label, 'swatch' => $value->swatch,
                ])->all(),
            ])->all(),
            'variants' => $variants->map(fn (SiteProductVariant $variant) => array_filter([
                'id' => $variant->id,
                'value_ids' => $variant->value_ids,
                'label' => $variant->label(),
                'price' => $this->unitPrice($variant),
                'in_stock' => ! $this->track_stock || ($variant->stock ?? 0) >= $this->min_quantity,
            ] + ($owner ? [
                'sku' => $variant->sku,
                'stock' => $variant->stock,
                'own_price' => $variant->price,
                'is_visible' => $variant->is_visible,
            ] : []), fn ($value) => $value !== null))->all(),
        ] + ($owner ? [
            'track_stock' => $this->track_stock,
            'stock' => $this->stock,
            'is_visible' => $this->is_visible,
            'position' => (int) ($this->relationLoaded('pivot') ? $this->pivot->sort : $this->position),
            'websites' => $this->sites()->count(),
        ] : []);
    }

    /** The questions a customer answers on this item, with each answer's price change. */
    private function presentChoices(): array
    {
        return $this->choiceGroups()->with('choices')->get()->map(fn (SiteProductChoiceGroup $group) => [
            'id' => $group->id,
            'name' => $group->name,
            'required' => $group->required,
            'multiple' => $group->multiple,
            'min' => $group->least(),
            'max' => $group->most(),
            'choices' => $group->choices->map(fn (SiteProductChoice $choice) => [
                'id' => $choice->id,
                'name' => $choice->name,
                'price_delta' => $choice->price_delta,
                'available' => $choice->is_available,
                'default' => $choice->is_default,
            ])->all(),
        ])->all();
    }

    /** False when a required question has nothing left to pick (every protein is sold out, say). */
    private function choicesPossible(): bool
    {
        return $this->choiceGroups()->with('choices')->get()->every(
            fn (SiteProductChoiceGroup $group) => $group->least() === 0 || $group->choices->where('is_available', true)->count() >= $group->least()
        );
    }

    /** Whether any way of buying it is still available. */
    private function inStock($variants): bool
    {
        if (! $this->track_stock) {
            return true;
        }
        if ($this->options()->exists()) {
            return $variants->contains(fn (SiteProductVariant $variant) => ($variant->stock ?? 0) >= $this->min_quantity);
        }

        return ($this->stock ?? 0) >= $this->min_quantity;
    }

    public function applyUnitDefaults(): void
    {
        if (SiteUnits::exists($this->unit)) {
            $this->fill(SiteUnits::defaults($this->unit));
        }
    }
}
