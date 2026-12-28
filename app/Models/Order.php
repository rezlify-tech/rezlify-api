<?php

namespace App\Models;

use App\Enums\DeliveryMethod;
use App\Enums\OrderStatus;
use App\Support\AppSettings;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

class Order extends Model
{
    use HasFactory, HasUlids;

    protected $fillable = [
        'listing_id',
        'size',
        'buyer_id',
        'seller_id',
        'quantity',
        'item_count',
        'item_amount',
        'fee_amount',
        'seller_amount',
        'processor_fee',
        'delivery_method',
        'delivery_note',
    ];

    /** The release code never goes out in a general toArray(); OrderResource shows it to the buyer only. */
    protected $hidden = ['release_code'];

    protected function casts(): array
    {
        return [
            'status' => OrderStatus::class,
            'delivery_method' => DeliveryMethod::class,
            'quantity' => 'integer',
            'item_count' => 'integer',
            'item_amount' => 'integer',
            'processor_fee' => 'integer',
            'fee_amount' => 'integer',
            'seller_amount' => 'integer',
            'paid_at' => 'datetime',
            'handed_over_at' => 'datetime',
            'auto_release_at' => 'datetime',
            'confirmed_at' => 'datetime',
            'released_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'refunded_at' => 'datetime',
            'release_code' => 'encrypted',
            'release_code_attempts' => 'integer',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (Order $order) {
            $order->reference ??= static::generateReference();
            $order->status ??= OrderStatus::PendingPayment;
        });
    }

    /* ------------------------------ relationships ----------------------------- */

    public function listing(): BelongsTo
    {
        return $this->belongsTo(Listing::class)->withTrashed();
    }

    /** A cart order's products (empty for a single-product order). */
    public function items(): HasMany
    {
        return $this->hasMany(OrderItem::class)->orderBy('id');
    }

    public function buyer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'buyer_id')->withTrashed();
    }

    public function seller(): BelongsTo
    {
        return $this->belongsTo(User::class, 'seller_id')->withTrashed();
    }

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    public function payout(): HasOne
    {
        return $this->hasOne(Payout::class)->latestOfMany();
    }

    public function events(): HasMany
    {
        return $this->hasMany(OrderEvent::class)->orderBy('created_at')->orderBy('id');
    }

    public function ledgerEntries(): HasMany
    {
        return $this->hasMany(LedgerEntry::class);
    }

    public function dispute(): HasOne
    {
        return $this->hasOne(Dispute::class);
    }

    public function review(): HasOne
    {
        return $this->hasOne(Review::class);
    }

    /* --------------------------------- helpers -------------------------------- */

    public function isCart(): bool
    {
        return ($this->item_count ?? 1) > 1;
    }

    /**
     * What this order holds, as [listing id => quantity]: every product of a cart order,
     * or the one product. Used to reserve, sell and put stock back.
     *
     * @return array<string, int>
     */
    public function lines(): array
    {
        if (! $this->isCart()) {
            return [$this->listing_id => (int) $this->quantity];
        }

        return $this->items()->pluck('quantity', 'listing_id')->map(fn ($q) => (int) $q)->all();
    }

    /** The title with the size and how many, so everyone who sees the order sees what to hand over. */
    public function withSize(?string $title): ?string
    {
        if ($title === null) {
            return null;
        }
        $title = $this->size ? "{$title} (size {$this->size})" : $title;

        return ! $this->isCart() && $this->quantity > 1 ? "{$title} × {$this->quantity}" : $title;
    }

    /** "iPhone 13" or "iPhone 13 and 2 more", for emails and notes. */
    public function summaryTitle(string $first): string
    {
        $more = ($this->item_count ?? 1) - 1;

        return $more > 0 ? "{$first} and {$more} more" : $this->withSize($first);
    }

    /** Fresh and frozen food: buyers check it when they collect it, so the window to report a problem is short. */
    public const PERISHABLE_RELEASE_HOURS = 12;

    /**
     * Hours after handover before the money goes to the seller (unless the buyer reports a problem).
     * Perishable food gets at most PERISHABLE_RELEASE_HOURS.
     */
    public function autoReleaseHours(): int
    {
        $hours = (int) AppSettings::get('auto_release_hours');
        $perishable = (bool) Listing::withTrashed()
            ->whereKey($this->listing_id)
            ->join('categories', 'categories.id', '=', 'listings.category_id')
            ->value('categories.is_perishable');

        return $perishable ? min($hours, self::PERISHABLE_RELEASE_HOURS) : $hours;
    }

    /** Readable, unambiguous reference, e.g. RZ-7KQ2M9 (no 0/O/1/I). Prefix comes from config/rezlify.php. */
    public static function generateReference(): string
    {
        $alphabet = '23456789ABCDEFGHJKLMNPQRSTUVWXYZ';
        $prefix = config('rezlify.order_prefix', 'RZ');

        do {
            $code = '';
            for ($i = 0; $i < 6; $i++) {
                $code .= $alphabet[random_int(0, strlen($alphabet) - 1)];
            }
            $reference = "{$prefix}-{$code}";
        } while (static::where('reference', $reference)->exists());

        return $reference;
    }

    /**
     * Work out the money split for an item price (kobo). The seller pays the fee:
     * a percentage of the price, never more than the cap. Both live in the settings table
     * (fee_percent, fee_cap_naira; a cap of 0 means no cap). Admins change them on the Settings page.
     *
     * @return array{item_amount: int, fee_amount: int, seller_amount: int}
     */
    public static function amountsFor(int $itemAmount): array
    {
        $feePercent = (float) AppSettings::get('fee_percent');
        $capKobo = (int) round((float) AppSettings::get('fee_cap_naira') * 100);

        $fee = (int) round($itemAmount * $feePercent / 100);
        if ($capKobo > 0) {
            $fee = min($fee, $capKobo);
        }

        return [
            'item_amount' => $itemAmount,
            'fee_amount' => $fee,
            'seller_amount' => $itemAmount - $fee,
        ];
    }

    public function isBuyer(User $user): bool
    {
        return $this->buyer_id === $user->getKey();
    }

    public function isSeller(User $user): bool
    {
        return $this->seller_id === $user->getKey();
    }

    /**
     * The only way an order's status should change. Checks the move is allowed,
     * stamps the matching timestamp and writes the history entry, all in one transaction.
     */
    public function transitionTo(OrderStatus $next, ?User $actor = null, ?string $note = null): self
    {
        return DB::transaction(function () use ($next, $actor, $note) {
            /** @var self $order */
            $order = static::whereKey($this->getKey())->lockForUpdate()->firstOrFail();
            $current = $order->status;

            if (! $current->canTransitionTo($next)) {
                throw new InvalidArgumentException(
                    "Order {$order->reference} cannot move from {$current->value} to {$next->value}."
                );
            }

            $order->status = $next;

            if ($column = $next->timestampColumn()) {
                $order->{$column} = now();
            }

            if ($next === OrderStatus::HandedOver) {
                $order->auto_release_at = now()->addHours($order->autoReleaseHours());
            }

            if ($next === OrderStatus::Disputed) {
                $order->auto_release_at = null;
            }

            $order->save();

            $order->events()->create([
                'actor_id' => $actor?->getKey(),
                'from_status' => $current->value,
                'to_status' => $next->value,
                'note' => $note,
            ]);

            $this->setRawAttributes($order->getAttributes(), true);

            return $this;
        });
    }

    /** Orders whose buyer never confirmed and the timer has run out. */
    public function scopeDueForAutoRelease($query)
    {
        return $query
            ->where('status', OrderStatus::HandedOver)
            ->whereNotNull('auto_release_at')
            ->where('auto_release_at', '<=', now());
    }

    public function shortReference(): string
    {
        return Str::after($this->reference, config('rezlify.order_prefix', 'RZ').'-');
    }
}
