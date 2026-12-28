<?php

namespace App\Services\Payments;

use App\Models\Listing;
use App\Models\SponsorPackage;
use App\Models\SponsorPayment;
use App\Models\User;
use App\Support\AppSettings;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Sponsored days, paid through Paystack. A notice is never trusted on its own:
 * we ask Paystack before the days are added.
 */
class SponsorPayments
{
    public function __construct(private Paystack $paystack) {}

    /** Whether sellers can buy right now. */
    public static function open(): bool
    {
        return AppSettings::get('sponsor_ads') === 'on' && app(Paystack::class)->enabled();
    }

    /**
     * @return array{payment: SponsorPayment, url: string, access_code: string}
     *
     * @throws PaymentUnavailable
     */
    public function start(User $user, Listing $listing, SponsorPackage $package, string $reach = 'nation'): array
    {
        $payment = SponsorPayment::create([
            'listing_id' => $listing->id,
            'user_id' => $user->id,
            'title' => Str::limit((string) $listing->title, 150, ''),
            'days' => $package->days,
            'amount' => $package->price,
            'reach' => $reach,
            'reference' => 'SP-'.Str::upper(Str::random(12)),
            'status' => SponsorPayment::PENDING,
        ]);
        $callback = rtrim((string) config('rezlify.web_url'), '/').'/account/ads';

        try {
            $started = $this->paystack->initialize($payment->reference, $payment->amount, (string) $user->email, $callback, [
                'purpose' => 'sponsored_ad',
                'listing' => $listing->id,
            ]);
        } catch (PaymentUnavailable $e) {
            $payment->delete();

            throw $e;
        }

        return ['payment' => $payment, 'url' => $started['url'], 'access_code' => basename((string) parse_url($started['url'], PHP_URL_PATH))];
    }

    /** Safe to call any number of times. */
    public function sync(SponsorPayment $payment): void
    {
        if ($payment->status !== SponsorPayment::PENDING) {
            return;
        }

        $seen = $this->paystack->verify($payment->reference);
        if ($seen['status'] !== 'success' || $seen['currency'] !== 'NGN' || $seen['amount'] < $payment->amount) {
            return;
        }

        DB::transaction(function () use ($payment, $seen) {
            $locked = SponsorPayment::whereKey($payment->id)->lockForUpdate()->first();
            if (! $locked || $locked->status === SponsorPayment::PAID) {
                return;
            }
            $locked->forceFill(['status' => SponsorPayment::PAID, 'paid_at' => now(), 'fees' => (int) ($seen['fees'] ?? 0)])->save();
            $listing = $locked->listing_id !== null ? Listing::query()->whereKey($locked->listing_id)->lockForUpdate()->first() : null;
            if ($listing) {
                self::addDays($listing, $locked->days, $locked->reach);
            }
        });
    }

    /** Days are added on top of any still running; the latest choice of where it shows applies to all of them. */
    public static function addDays(Listing $listing, int $days, string $reach = 'nation'): void
    {
        $running = $listing->isBoosted();
        $from = $running ? $listing->boosted_until : now();
        $listing->timestamps = false;
        $listing->forceFill([
            'boosted_until' => $from->copy()->addDays($days),
            'sponsor_reach' => $reach,
            'sponsor_end_mailed_at' => null,
        ] + ($running ? [] : ['sponsor_views_from' => (int) ($listing->views_count ?? 0)]))->save();
        $listing->timestamps = true;
    }
}
