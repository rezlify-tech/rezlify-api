<?php

namespace App\Models;

use DomainException;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

class SiteBasket extends Model
{
    use HasUlids;

    /** How long an untouched basket is kept. */
    public const KEEP_DAYS = 30;

    protected $fillable = ['token', 'expires_at'];

    protected function casts(): array
    {
        return ['expires_at' => 'datetime'];
    }

    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(SiteBasketItem::class)->orderBy('id');
    }

    /** A new, empty basket for this site. The token goes back to the visitor's browser. */
    public static function startFor(Site $site): self
    {
        return $site->baskets()->create([
            'token' => Str::random(48),
            'expires_at' => now()->addDays(self::KEEP_DAYS),
        ]);
    }

    /** The visitor's live basket on this site, found by the token their browser sent. */
    public static function findFor(Site $site, ?string $token): ?self
    {
        if (! $token) {
            return null;
        }

        return $site->baskets()->where('token', $token)->where('expires_at', '>', now())->first();
    }

    /**
     * Adds an amount of a product (and the picked variant) to the basket.
     * Adding the same thing again adds to the same line.
     *
     * @throws DomainException with a message the visitor can read
     */
    public function add(SiteProduct $product, float $quantity, ?SiteProductVariant $variant = null, array $choiceIds = [], ?string $note = null): SiteBasketItem
    {
        $picked = \App\Support\SiteChoices::resolve($product, $choiceIds);
        $note = \App\Support\SiteChoices::cleanNote($note);
        $existing = $this->lineFor($product, $variant, $picked['ids'], $note);
        $total = $quantity + ($existing?->quantity ?? 0.0);

        $this->checkAllowed($product, $total, $variant);

        $line = $existing ?? new SiteBasketItem([
            'site_product_id' => $product->id,
            'site_product_variant_id' => $variant?->id,
            'choices' => $picked['ids'] ?: null,
            'note' => $note,
        ]);
        $line->quantity = $total;
        $this->items()->save($line);
        $this->touchExpiry();

        return $line;
    }

    /** Sets the amount on a line. Zero removes it. */
    public function setQuantity(SiteBasketItem $line, float $quantity): void
    {
        if ($quantity <= 0) {
            $line->delete();

            return;
        }

        $this->checkAllowed($line->product, $quantity, $line->variant);
        $line->update(['quantity' => $quantity]);
        $this->touchExpiry();
    }

    public function clear(): void
    {
        $this->items()->delete();
    }

    /**
     * What the basket is worth right now. Lines whose product was hidden or removed are left out, so a
     * visitor never pays for something the owner has taken down.
     *
     * @return array{lines: array<int, array<string, mixed>>, count: int, subtotal: int}
     */
    public function summary(): array
    {
        $lines = [];
        $subtotal = 0;
        $lead = 0;

        foreach ($this->items()->with(['product', 'variant'])->get() as $line) {
            $product = $line->product;
            if (! $product || ! $this->sells($product) || ! $product->is_visible || ($line->variant && ! $line->variant->is_visible)) {
                continue;
            }

            // Prices come from what the owner has set now, so a changed price or a sold-out choice shows up here.
            $picks = [];
            $delta = 0;
            $choicesOk = true;
            try {
                $resolved = \App\Support\SiteChoices::resolve($product, $line->choices ?? []);
                $picks = $resolved['picks'];
                $delta = $resolved['delta'];
            } catch (DomainException) {
                $choicesOk = false;
            }

            $unitPrice = \App\Support\SiteChoices::unitPrice($product->unitPrice($line->variant), $delta);
            $lineTotal = (int) round($unitPrice * $line->quantity);
            $subtotal += $lineTotal;
            $lead = max($lead, (int) $product->lead_days);

            $lines[] = [
                'id' => $line->id,
                'product_id' => $product->id,
                'name' => $product->name,
                // The product's main photo, so the customer sees what is in the basket.
                'image' => ($photo = $product->photos[0] ?? null) ? \Illuminate\Support\Facades\Storage::disk(\App\Support\ImageStore::disk())->url($photo) : null,
                'variant' => $line->variant?->label(),
                'choices' => $picks,
                'note' => $line->note,
                'note_label' => $product->note_label,
                'lead_days' => (int) $product->lead_days,
                'quantity' => $line->quantity,
                'quantity_label' => \App\Support\SiteUnits::label($product->unit, $line->quantity),
                'unit_price' => $unitPrice,
                'line_total' => $lineTotal,
                'in_stock' => $choicesOk && $product->acceptsQuantity($line->quantity, $line->variant),
                'min_quantity' => $product->min_quantity,
                'quantity_step' => $product->quantity_step,
            ];
        }

        return ['lines' => $lines, 'count' => count($lines), 'subtotal' => $subtotal, 'lead_days' => $lead, 'earliest_on' => $lead > 0 ? \App\Support\SiteLeadTime::earliest($lead) : null, 'online_payment' => $this->site ? \App\Services\Payments\Paystack::siteCanTakePayments($this->site) : false, 'card_fee_payer' => $this->site ? \App\Support\CardFee::payer($this->site) : 'business', 'delivery' => $this->site ? \App\Support\SiteDelivery::for($this->site) : null, 'kitchen' => $this->site ? \App\Support\SiteKitchen::status($this->site) : null];
    }

    /** The line holding this same thing: same item, variant, choices and note. */
    /** Whether the product is still on the basket's website. */
    public function sells(SiteProduct $product): bool
    {
        return $product->sites()->whereKey($this->site_id)->exists();
    }

    private function lineFor(SiteProduct $product, ?SiteProductVariant $variant, array $choiceIds = [], ?string $note = null): ?SiteBasketItem
    {
        return $this->items()
            ->where('site_product_id', $product->id)
            ->where('site_product_variant_id', $variant?->id)
            ->get()
            ->first(fn (SiteBasketItem $line) => array_map('intval', $line->choices ?? []) === $choiceIds && $line->note === $note);
    }

    private function checkAllowed(SiteProduct $product, float $quantity, ?SiteProductVariant $variant): void
    {
        if (! $this->sells($product) || ! $product->is_visible) {
            throw new DomainException('This item is not available.');
        }

        $needsVariant = $product->options()->exists();
        if ($needsVariant && ! $variant) {
            throw new DomainException('Please choose the options first (for example size or colour).');
        }
        if ($variant && ($variant->site_product_id !== $product->id || ! $variant->is_visible)) {
            throw new DomainException('That choice is not available.');
        }

        if ($quantity < $product->min_quantity) {
            throw new DomainException('The least you can buy is '.\App\Support\SiteUnits::label($product->unit, $product->min_quantity).'.');
        }

        $available = $product->availableStock($variant);
        if ($available !== null && $quantity > $available) {
            throw new DomainException($available > 0
                ? 'Only '.\App\Support\SiteUnits::label($product->unit, $available).' left.'
                : 'This item is sold out.');
        }

        if (! $product->acceptsQuantity($quantity, $variant)) {
            throw new DomainException('Amounts go up in steps of '.\App\Support\SiteUnits::label($product->unit, $product->quantity_step).'.');
        }
    }

    private function touchExpiry(): void
    {
        $this->update(['expires_at' => now()->addDays(self::KEEP_DAYS)]);
    }
}
