<?php

namespace App\Models;

use App\Support\SiteUnits;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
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
        'name', 'slug', 'description', 'price', 'compare_at_price', 'unit', 'min_quantity', 'quantity_step',
        'track_stock', 'stock', 'photos', 'is_visible', 'position',
    ];

    protected function casts(): array
    {
        return [
            'price' => 'integer',
            'compare_at_price' => 'integer',
            'min_quantity' => 'float',
            'quantity_step' => 'float',
            'stock' => 'float',
            'track_stock' => 'boolean',
            'photos' => 'array',
            'is_visible' => 'boolean',
        ];
    }

    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class);
    }

    public function options(): HasMany
    {
        return $this->hasMany(SiteProductOption::class)->orderBy('position');
    }

    public function variants(): HasMany
    {
        return $this->hasMany(SiteProductVariant::class);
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

        $this->variants()->whereNotIn('combination', array_keys($wanted))->delete();

        $have = $this->variants()->pluck('combination')->all();
        foreach ($wanted as $key => $ids) {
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

    public function applyUnitDefaults(): void
    {
        if (SiteUnits::exists($this->unit)) {
            $this->fill(SiteUnits::defaults($this->unit));
        }
    }
}
