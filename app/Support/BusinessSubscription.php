<?php

namespace App\Support;

use App\Models\Shop;
use App\Models\ShopRenewal;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * A business account's paid time: what the owner and the admins see about it,
 * and renewing it. Free months start on approval; after that each renewal adds a period.
 */
class BusinessSubscription
{
    /** What the owner's dashboard and the admin list show. Null until the business is approved. */
    public static function present(Shop $shop): ?array
    {
        $state = $shop->subscriptionState();
        if ($state === null) {
            return null;
        }

        $end = $shop->subscription_ends_at;
        $renewals = $shop->relationLoaded('renewals') ? $shop->renewals : $shop->renewals()->get();
        $pending = $renewals->firstWhere('status', ShopRenewal::REQUESTED);
        $lastDeclined = $renewals->first();
        $bank = config('rezlify.business_bank');

        return [
            'state' => $state,
            'endsAt' => $end->toIso8601String(),
            'graceEndsAt' => $shop->graceEndsAt()->toIso8601String(),
            // Whole days until it ends (negative once it has ended).
            'daysLeft' => (int) floor(now()->startOfDay()->diffInDays($end->copy()->startOfDay(), false)),
            'adsHidden' => $state === 'lapsed',
            'isFreePeriod' => ! $renewals->contains('status', ShopRenewal::CONFIRMED),
            'renewal' => [
                'feeNaira' => (int) AppSettings::get('business_fee_naira'),
                'periodMonths' => (int) AppSettings::get('business_period_months'),
                'reference' => $shop->paymentReference(),
                'bank' => ($bank['account_number'] ?? null) ? [
                    'name' => $bank['name'],
                    'accountNumber' => $bank['account_number'],
                    'accountName' => $bank['account_name'],
                ] : null,
            ],
            'pendingRequest' => $pending ? [
                'requestedAt' => $pending->created_at->toIso8601String(),
                'payerName' => $pending->payer_name,
                'amountNaira' => $pending->amount_naira,
                'note' => $pending->note,
            ] : null,
            // The latest decision, if it was a "no", so the owner knows why.
            'lastDeclined' => ! $pending && $lastDeclined?->status === ShopRenewal::DECLINED ? [
                'at' => $lastDeclined->decided_at?->toIso8601String(),
                'reason' => $lastDeclined->note,
            ] : null,
            'history' => $renewals->where('status', ShopRenewal::CONFIRMED)->take(5)->map(fn (ShopRenewal $r) => [
                'paidAt' => $r->decided_at?->toIso8601String(),
                'amountNaira' => $r->amount_naira,
                'months' => $r->months,
                'periodEndsAt' => $r->period_ends_at?->toIso8601String(),
            ])->values(),
        ];
    }

    /**
     * An admin confirms a payment: add the months from the end date, or from today if it has
     * already ended. Uses the business's "I've paid" request if there is one.
     */
    public static function renew(Shop $shop, User $admin, ?int $months = null, ?int $amountNaira = null): Shop
    {
        $months ??= (int) AppSettings::get('business_period_months');
        $amountNaira ??= (int) AppSettings::get('business_fee_naira');

        DB::transaction(function () use ($shop, $admin, $months, $amountNaira) {
            $locked = Shop::whereKey($shop->id)->lockForUpdate()->first();
            $from = $locked->subscription_ends_at && $locked->subscription_ends_at->isFuture() ? $locked->subscription_ends_at : now();
            $newEnd = $from->copy()->addMonths($months);

            $renewal = $locked->renewals()->where('status', ShopRenewal::REQUESTED)->first() ?? new ShopRenewal(['shop_id' => $locked->id]);
            $renewal->fill([
                'status' => ShopRenewal::CONFIRMED,
                'amount_naira' => $amountNaira,
                'months' => $months,
                'period_ends_at' => $newEnd,
                'decided_by' => $admin->id,
                'decided_at' => now(),
            ])->save();

            $locked->forceFill(['subscription_ends_at' => $newEnd, 'subscription_reminder' => null])->save();
        });

        $fresh = $shop->fresh(['user']);
        Emails::businessRenewed($fresh);

        return $fresh;
    }
}
