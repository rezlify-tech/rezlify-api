<?php

namespace App\Models;

use App\Support\AppSettings;
use App\Support\SiteUnits;
use DomainException;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Facades\DB;

class SiteOrder extends Model
{
    use HasUlids;

    public const NEW = 'new';

    public const CONFIRMED = 'confirmed';

    public const COMPLETED = 'completed';

    public const CANCELLED = 'cancelled';

    // payment_status
    public const UNPAID = 'unpaid';

    public const PENDING = 'pending';

    public const PAID = 'paid';

    public const EXPIRED = 'expired';

    public const REFUND_DUE = 'refund_due';

    public const REFUNDED = 'refunded';

    /** From each status, where the owner may move an order next. */
    public const NEXT = [
        self::NEW => [self::CONFIRMED, self::CANCELLED],
        self::CONFIRMED => [self::COMPLETED, self::CANCELLED],
        self::COMPLETED => [],
        self::CANCELLED => [],
    ];

    protected $fillable = ['customer_name', 'phone', 'email', 'delivery_method', 'address', 'note', 'subtotal', 'status', 'payment_status', 'status_changed_at', 'payment_reference', 'amount_paid', 'payment_expires_at', 'paid_at', 'provider_fee', 'rezlify_fee', 'owner_amount', 'release_at', 'refunded_at', 'delivery_fee', 'delivery_area', 'delivery_fee_online', 'delivery_eta', 'needed_on', 'delivery_slot', 'dispatched_at', 'rider_name', 'rider_phone', 'online_fee'];

    protected function casts(): array
    {
        return ['subtotal' => 'integer', 'amount_paid' => 'integer', 'status_changed_at' => 'datetime', 'payment_expires_at' => 'datetime', 'paid_at' => 'datetime', 'provider_fee' => 'integer', 'rezlify_fee' => 'integer', 'owner_amount' => 'integer', 'release_at' => 'datetime', 'refunded_at' => 'datetime', 'delivery_fee' => 'integer', 'delivery_fee_online' => 'boolean', 'needed_on' => 'date', 'dispatched_at' => 'datetime'];
    }

    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(SiteOrderItem::class);
    }

    public function payout(): HasOne
    {
        return $this->hasOne(SiteOrderPayout::class);
    }

    /**
     * What the business receives for goods worth $subtotal when Paystack charged us $providerFee (all kobo).
     * Uses the admin's settings as they are right now, so the split is fixed when the customer pays.
     *
     * @return array{rezlify_fee: int, provider_fee: int, owner_amount: int}
     */
    public static function split(int $subtotal, int $providerFee): array
    {
        $percent = (float) AppSettings::get('site_order_fee_percent');
        $rezlifyFee = (int) round($subtotal * $percent / 100);
        $ownerPays = AppSettings::get('site_order_fee_payer') === 'owner' ? $providerFee : 0;

        return [
            'rezlify_fee' => $rezlifyFee,
            'provider_fee' => $providerFee,
            'owner_amount' => max(0, $subtotal - $rezlifyFee - $ownerPays),
        ];
    }

    /**
     * Turns the basket into an order. Everything is checked again against the live products and stock,
     * the price of each line is copied, stock is taken off, and the basket is emptied, all or nothing.
     * If two customers want the last item, the second is told it is gone.
     *
     * @param  array{customer_name: string, phone: string, email?: ?string, delivery_method: string, address?: ?string, note?: ?string}  $customer
     *
     * @throws DomainException with a message the customer can read
     */
    public static function placeFrom(SiteBasket $basket, array $customer, ?string $ipHash = null): self
    {
        return DB::transaction(function () use ($basket, $customer, $ipHash) {
            $lines = $basket->items()->get();
            if ($lines->isEmpty()) {
                throw new DomainException('Your basket is empty.');
            }

            $order = new self($customer);
            $order->site_id = $basket->site_id;
            $order->code = self::freeCode($basket->site_id);
            $order->subtotal = 0;
            $order->ip_hash = $ipHash;
            $order->save();

            foreach ($lines as $line) {
                // Locked so two checkouts can't both take the last one.
                $product = SiteProduct::query()->whereKey($line->site_product_id)->lockForUpdate()->first();
                $variant = $line->site_product_variant_id
                    ? SiteProductVariant::query()->whereKey($line->site_product_variant_id)->lockForUpdate()->first()
                    : null;

                if (! $product || ! $basket->sells($product) || ! $product->is_visible || ($line->site_product_variant_id && (! $variant || ! $variant->is_visible))) {
                    throw new DomainException('Something in your basket is no longer available. Please check it and try again.');
                }
                if (! $product->acceptsQuantity($line->quantity, $variant)) {
                    $name = $product->name.($variant ? ' ('.$variant->label().')' : '');
                    throw new DomainException("There isn't enough of {$name} left. Please change the amount and try again.");
                }

                try {
                    $picked = \App\Support\SiteChoices::resolve($product, $line->choices ?? []);
                } catch (DomainException $e) {
                    throw new DomainException($product->name.': '.$e->getMessage());
                }

                $unitPrice = \App\Support\SiteChoices::unitPrice($product->unitPrice($variant), $picked['delta']);
                $order->items()->create([
                    'choices' => $picked['picks'] ?: null,
                    'note' => $line->note,
                    'site_product_id' => $product->id,
                    'site_product_variant_id' => $variant?->id,
                    'name' => $product->name,
                    'variant_label' => $variant?->label(),
                    'unit' => $product->unit,
                    'quantity' => $line->quantity,
                    'unit_price' => $unitPrice,
                    'line_total' => (int) round($unitPrice * $line->quantity),
                ]);

                if ($product->track_stock) {
                    $variant
                        ? $variant->update(['stock' => ($variant->stock ?? 0) - $line->quantity])
                        : $product->update(['stock' => ($product->stock ?? 0) - $line->quantity]);
                }
            }

            $order->update(['subtotal' => (int) $order->items()->sum('line_total')]);
            $basket->clear();

            return $order->fresh('items');
        });
    }

    /** What the customer pays with the order: the goods, plus the delivery fee when it is paid online. Kobo. */
    public function chargeable(): int
    {
        return (int) $this->subtotal + ($this->delivery_fee_online ? (int) $this->delivery_fee : 0) + (int) $this->online_fee;
    }

    /**
     * The split for this order. Rezlify's fee is taken on the goods only; a delivery fee paid online goes to the
     * business in full, since the business pays the rider.
     *
     * @return array{rezlify_fee: int, provider_fee: int, owner_amount: int}
     */
    public function splitFor(int $providerFee): array
    {
        // The customer paid the card charge on top: none of it comes out of the business's share.
        // The business chose to pay it: it does, whatever the admin default. A business that never chose follows the admin setting.
        $chose = $this->site?->card_fee_payer;
        $split = self::split((int) $this->subtotal, (int) $this->online_fee > 0 ? 0 : $providerFee);
        if ((int) $this->online_fee === 0 && $chose === 'business') {
            $split['owner_amount'] = max(0, (int) $this->subtotal - $split['rezlify_fee'] - $providerFee);
        }
        $split['provider_fee'] = $providerFee;
        $split['owner_amount'] += $this->delivery_fee_online ? (int) $this->delivery_fee : 0;

        return $split;
    }

    /**
     * The owner sends the order out. Only a confirmed delivery order can go out; sending it again just updates the rider.
     * Returns true the first time, so the customer is told once.
     *
     * @throws DomainException when the order can't be sent out
     */
    public function dispatch(?string $riderName, ?string $riderPhone): bool
    {
        if ($this->delivery_method !== 'delivery' || $this->status !== self::CONFIRMED) {
            throw new DomainException('Only a confirmed order for delivery can be marked as out for delivery.');
        }

        $first = $this->dispatched_at === null;
        $this->update([
            'dispatched_at' => $this->dispatched_at ?? now(),
            'rider_name' => filled($riderName) ? trim($riderName) : null,
            'rider_phone' => filled($riderPhone) ? $riderPhone : null,
            'status_changed_at' => $first ? now() : $this->status_changed_at,
        ]);

        return $first;
    }

    /** Waits for the customer to pay online: a reference for Paystack, and a time limit to finish. */
    public function startOnlinePayment(): void
    {
        $this->update([
            'payment_status' => self::PENDING,
            'online_fee' => \App\Support\CardFee::surchargeFor($this),
            'payment_reference' => 'rzs_'.strtolower((string) \Illuminate\Support\Str::ulid()),
            'payment_expires_at' => now()->addMinutes((int) config('rezlify.site_orders.payment_expires_minutes', 30)),
        ]);
    }

    /**
     * Records the customer's payment. Returns PAID the first time, REFUND_DUE if the order had already
     * been cancelled (the money must go back), or null when nothing changed (already settled, or too little).
     */
    public function markPaid(int $amount, int $providerFee = 0): ?string
    {
        return DB::transaction(function () use ($amount, $providerFee) {
            $order = self::query()->whereKey($this->id)->lockForUpdate()->first();
            if (! $order || in_array($order->payment_status, [self::PAID, self::REFUND_DUE], true) || $amount < $order->chargeable()) {
                return null;
            }

            $late = $order->status === self::CANCELLED;
            $order->update([
                'payment_status' => $late ? self::REFUND_DUE : self::PAID,
                'amount_paid' => $amount,
                'paid_at' => now(),
            ] + ($late ? [] : $order->splitFor($providerFee)));
            $this->refresh();

            return $late ? self::REFUND_DUE : self::PAID;
        });
    }

    /** The customer never paid: cancel the order and put the stock back. Does nothing if payment arrived meanwhile. */
    public function expireUnpaid(): bool
    {
        return DB::transaction(function () {
            $order = self::query()->whereKey($this->id)->lockForUpdate()->first();
            if (! $order || $order->payment_status !== self::PENDING) {
                return false;
            }

            $order->putStockBack();
            $order->update(['status' => self::CANCELLED, 'payment_status' => self::EXPIRED, 'status_changed_at' => now()]);

            return true;
        });
    }

    /** Orders the customer is still expected to pay for are not the owner's business yet. */
    public function scopeVisibleToOwner($query)
    {
        return $query->whereNotIn('payment_status', [self::PENDING, self::EXPIRED]);
    }

    /**
     * Moves the order on. Cancelling puts the stock back.
     *
     * @throws DomainException when the move isn't allowed
     */
    public function moveTo(string $status): void
    {
        if (! in_array($status, self::NEXT[$this->status] ?? [], true)) {
            throw new DomainException("An order that is {$this->status} can't be marked {$status}.");
        }

        DB::transaction(function () use ($status) {
            if ($status === self::CANCELLED) {
                $this->putStockBack();
            }
            $this->update([
                'status' => $status,
                'status_changed_at' => now(),
                // A paid order that is cancelled means the customer is owed their money back.
                ...($status === self::CANCELLED && $this->payment_status === self::PAID ? ['payment_status' => self::REFUND_DUE] : []),
                // A paid order that is done is paid out to the business once the waiting time is over.
                ...($status === self::COMPLETED && $this->payment_status === self::PAID ? ['release_at' => now()->addHours((int) AppSettings::get('site_order_release_hours'))] : []),
            ]);
        });
    }

    public function putStockBack(): void
    {
        foreach ($this->items()->get() as $item) {
            $product = $item->site_product_id ? SiteProduct::query()->whereKey($item->site_product_id)->lockForUpdate()->first() : null;
            if (! $product || ! $product->track_stock) {
                continue;
            }
            $variant = $item->site_product_variant_id ? SiteProductVariant::query()->whereKey($item->site_product_variant_id)->lockForUpdate()->first() : null;

            if ($variant) {
                $variant->update(['stock' => ($variant->stock ?? 0) + $item->quantity]);
            } elseif (! $item->site_product_variant_id) {
                $product->update(['stock' => ($product->stock ?? 0) + $item->quantity]);
            }
        }
    }

    public function present(bool $owner = false): array
    {
        return [
            'id' => $this->id,
            'code' => $this->code,
            'status' => $this->status,
            'payment_status' => $this->payment_status,
            'delivery_method' => $this->delivery_method,
            'subtotal' => $this->subtotal,
            'delivery_fee' => (int) $this->delivery_fee,
            'delivery_area' => $this->delivery_area,
            'delivery_fee_online' => (bool) $this->delivery_fee_online,
            // What is paid with the order, and what the customer still pays the rider on delivery.
            'total' => $this->chargeable(),
            'pay_rider' => $this->delivery_method === 'delivery' && ! $this->delivery_fee_online ? (int) $this->delivery_fee : 0,
            'delivery_eta' => $this->delivery_eta,
            'needed_on' => $this->needed_on?->toDateString(),
            'delivery_slot' => $this->delivery_slot,
            'delivery_slot_label' => \App\Support\SiteDeliverySlots::label($this->delivery_slot),
            'dispatched_at' => $this->dispatched_at?->toIso8601String(),
            'rider_name' => $this->rider_name,
            'rider_phone' => $this->rider_phone,
            'created_at' => $this->created_at?->toIso8601String(),
            'items' => $this->items->map(fn (SiteOrderItem $item) => [
                'name' => $item->name,
                'variant' => $item->variant_label,
                'choices' => $item->choices ?? [],
                'note' => $item->note,
                'quantity' => $item->quantity,
                'quantity_label' => SiteUnits::label($item->unit, $item->quantity),
                'unit_price' => $item->unit_price,
                'line_total' => $item->line_total,
            ])->all(),
        ] + ($owner ? [
            'customer_name' => $this->customer_name,
            'phone' => $this->phone,
            'email' => $this->email,
            'address' => $this->address,
            'note' => $this->note,
            'next' => self::NEXT[$this->status] ?? [],
            'earnings' => $this->payment_status === self::PAID ? [
                'you_receive' => $this->owner_amount,
                'rezlify_fee' => $this->rezlify_fee,
                'payment_fee' => max(0, $this->chargeable() - (int) $this->rezlify_fee - (int) $this->owner_amount), // Paystack's charge, when it comes out of the payout
                'payout_status' => $this->payout?->status ?? ($this->status === self::COMPLETED ? 'waiting' : 'not_due'),
                'release_at' => $this->release_at?->toIso8601String(),
            ] : null,
        ] : []);
    }

    private static function freeCode(string $siteId): string
    {
        do {
            // No 0, O, 1, I or L: easy to read out loud.
            $code = '';
            for ($i = 0; $i < 6; $i++) {
                $code .= 'ABCDEFGHJKMNPQRSTUVWXYZ23456789'[random_int(0, 30)];
            }
        } while (self::query()->where('site_id', $siteId)->where('code', $code)->exists());

        return $code;
    }
}
