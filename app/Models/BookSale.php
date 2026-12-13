<?php

namespace App\Models;

use App\Support\AppSettings;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Facades\DB;

/** A reader's purchase of a published book. Amounts in kobo. */
class BookSale extends Model
{
    public const PENDING = 'pending';

    public const PAID = 'paid';

    public const FAILED = 'failed';

    protected $fillable = ['sermon_book_id', 'user_id', 'buyer_name', 'buyer_email', 'reference', 'amount', 'status', 'provider_fee', 'rezlify_fee', 'author_amount', 'paid_at', 'release_at', 'refunded_at'];

    protected function casts(): array
    {
        return ['amount' => 'integer', 'provider_fee' => 'integer', 'rezlify_fee' => 'integer', 'author_amount' => 'integer', 'paid_at' => 'datetime', 'release_at' => 'datetime', 'refunded_at' => 'datetime'];
    }

    public function book(): BelongsTo
    {
        return $this->belongsTo(SermonBook::class, 'sermon_book_id');
    }

    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function payout(): HasOne
    {
        return $this->hasOne(BookSalePayout::class);
    }

    /**
     * What the author receives for a book sold at $price when Paystack charged us $providerFee (all kobo).
     * Uses the admin's settings as they are right now, so the split is fixed when the reader pays.
     *
     * @return array{rezlify_fee: int, provider_fee: int, author_amount: int}
     */
    public static function split(int $price, int $providerFee): array
    {
        $percent = (float) AppSettings::get('book_sale_fee_percent');
        $rezlifyFee = (int) round($price * $percent / 100);
        $authorPays = AppSettings::get('book_sale_fee_payer') === 'author' ? $providerFee : 0;

        return [
            'rezlify_fee' => $rezlifyFee,
            'provider_fee' => $providerFee,
            'author_amount' => max(0, $price - $rezlifyFee - $authorPays),
        ];
    }

    /**
     * Records that the reader paid. Safe to call any number of times: the money is only counted once, and only if
     * the full price arrived. Returns true the first time it counts.
     */
    public function markPaid(int $amountPaid, int $providerFee = 0): bool
    {
        return DB::transaction(function () use ($amountPaid, $providerFee) {
            $sale = self::query()->whereKey($this->id)->lockForUpdate()->first();
            if (! $sale || $sale->status === self::PAID || $amountPaid < $sale->amount) {
                return false;
            }

            $hours = (int) AppSettings::get('book_sale_release_hours');
            $sale->update([
                'status' => self::PAID,
                'paid_at' => now(),
                'release_at' => now()->addHours($hours),
            ] + self::split($sale->amount, $providerFee));
            $this->refresh();

            return true;
        });
    }
}
