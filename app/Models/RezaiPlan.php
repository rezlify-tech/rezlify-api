<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Someone's monthly Rezlify AI plan. `amount` is in kobo: the price they agreed to. */
class RezaiPlan extends Model
{
    protected $guarded = [];

    protected $hidden = ['authorization'];

    protected function casts(): array
    {
        return ['renews_at' => 'datetime', 'renews' => 'boolean', 'authorization' => 'encrypted', 'tried_at' => 'datetime',
            'reminded_at' => 'datetime', 'cancelled_at' => 'datetime', 'amount' => 'integer', 'credits' => 'integer', 'attempts' => 'integer'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class)->withTrashed();
    }

    /**
     * A month has been paid for. Call inside the transaction that marks the payment paid.
     *
     * @param  array<string, mixed>  $card  what Paystack says about how it was paid
     */
    public static function paid(AiTopUp $topUp, array $card): void
    {
        $plan = self::query()->where('user_id', $topUp->user_id)->lockForUpdate()->first() ?? new self(['user_id' => $topUp->user_id]);
        // Paid early: the new month starts where the old one ends.
        $from = $plan->renews_at?->isFuture() ? $plan->renews_at->copy() : now();
        $ends = $from->addMonthNoOverflow();
        $plan->fill(['amount' => $topUp->amount, 'credits' => $topUp->uses, 'renews_at' => $ends, 'attempts' => 0, 'tried_at' => null, 'reminded_at' => null]);
        // The first month decides whether it renews by itself: only a card that may be charged again.
        if ($topUp->kind === 'plan') {
            $again = ($card['channel'] ?? '') === 'card' && ($card['reusable'] ?? false) && ! empty($card['authorization_code']);
            $plan->fill(['renews' => $again, 'authorization' => $again ? $card['authorization_code'] : null, 'cancelled_at' => null]);
        }
        $plan->save();
        // Unused credits carry over for one month.
        $topUp->forceFill(['expires_at' => $ends->copy()->addMonthNoOverflow()])->save();
    }

    /** @return array<string, mixed>|null null once it is over */
    public function present(): ?array
    {
        if (! $this->renews && $this->renews_at->isPast()) {
            return null;
        }

        return ['price' => intdiv($this->amount, 100), 'credits' => $this->credits, 'renews' => $this->renews, 'until' => $this->renews_at->toIso8601String()];
    }
}
