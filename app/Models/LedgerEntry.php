<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * Append-only record of where every naira is. Accounts: escrow, platform_fees,
 * seller_payable, refunds. Entries are never edited or deleted, only added.
 */
class LedgerEntry extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['order_id', 'booking_id', 'account', 'direction', 'amount', 'description'];

    protected function casts(): array
    {
        return [
            'amount' => 'integer',
            'created_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Ledger entries cannot be changed.'));
        static::deleting(fn () => throw new LogicException('Ledger entries cannot be deleted.'));
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    /** Current balance of an account (credits minus debits), in kobo. */
    public static function balance(string $account): int
    {
        return (int) static::where('account', $account)
            ->selectRaw("COALESCE(SUM(CASE WHEN direction = 'credit' THEN amount ELSE -amount END), 0) AS balance")
            ->value('balance');
    }
}
