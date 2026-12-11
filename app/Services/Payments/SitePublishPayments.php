<?php

namespace App\Services\Payments;

use App\Models\Site;
use App\Models\SitePublishPayment;
use App\Models\User;
use App\Support\PublishEmails;
use App\Support\PublishingAccess;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Pays to put websites live. The money goes to Rezlify through Paystack. As elsewhere, a notice is never trusted on its
 * own: we ask Paystack before putting anything live, and only once, however many times the page, the webhook or a retry asks.
 */
class SitePublishPayments
{
    public function __construct(private Paystack $paystack) {}

    /**
     * Records the payment and starts it. The amount is worked out here, never taken from the request.
     * access_code lets the page open Paystack's pop-up; url is the same payment on Paystack's own page.
     *
     * @param  array<int, string>  $siteIds
     * @return array{payment: SitePublishPayment, url: string, access_code: string}
     *
     * @throws PaymentUnavailable
     */
    public function start(User $user, array $siteIds): array
    {
        $siteIds = array_values(array_unique($siteIds));
        $payment = SitePublishPayment::create([
            'user_id' => $user->id,
            'site_ids' => $siteIds,
            'months' => PublishingAccess::MONTHS,
            'amount' => PublishingAccess::priceKobo() * count($siteIds),
            'reference' => 'PB-'.Str::upper(Str::random(12)),
            'status' => SitePublishPayment::PENDING,
        ]);

        $callback = rtrim((string) config('rezlify.web_url'), '/').'/account/website/publish?pay='.$payment->reference;

        try {
            $started = $this->paystack->initialize($payment->reference, $payment->amount, (string) $user->email, $callback, [
                'purpose' => 'site_publish',
                'sites' => count($siteIds),
            ]);
        } catch (PaymentUnavailable $e) {
            $payment->delete();

            throw $e;
        }

        // Paystack's pay page address ends with the access code.
        $code = basename((string) parse_url($started['url'], PHP_URL_PATH));

        return ['payment' => $payment, 'url' => $started['url'], 'access_code' => $code];
    }

    /** Asks Paystack about a payment still waiting and puts the websites live if the money arrived. Safe to call any number of times. */
    public function sync(SitePublishPayment $payment): SitePublishPayment
    {
        if ($payment->status !== SitePublishPayment::PENDING) {
            return $payment;
        }

        $seen = $this->paystack->verify($payment->reference);
        if ($seen['status'] === 'success' && $seen['currency'] === 'NGN' && $seen['amount'] >= $payment->amount) {
            $this->settle($payment, (int) ($seen['fees'] ?? 0));
        }

        return $payment->fresh();
    }

    /**
     * Marks it paid and gives each website its time, exactly once.
     * Paying again while time is left adds the months on to the end. A website that was switched off for running out comes back.
     * A website that was never published goes live now.
     */
    public function settle(SitePublishPayment $payment, int $fees = 0): void
    {
        $settled = null;

        DB::transaction(function () use ($payment, $fees, &$settled) {
            $locked = SitePublishPayment::whereKey($payment->id)->lockForUpdate()->first();
            if (! $locked || $locked->status === SitePublishPayment::PAID) {
                return;
            }

            $now = now();
            $locked->forceFill(['status' => SitePublishPayment::PAID, 'paid_at' => $now, 'fees' => $fees])->save();

            foreach (Site::query()->whereIn('id', $locked->site_ids)->where('user_id', $locked->user_id)->lockForUpdate()->get() as $site) {
                $from = ($site->paid_until && $site->paid_until->copy()->endOfDay()->isFuture()) ? $site->paid_until->copy() : $now->copy()->startOfDay();
                $site->forceFill(['paid_until' => $from->addMonthsNoOverflow($locked->months), 'publish_reminder' => null]);

                if (PublishingAccess::isExpired($site)) {
                    $site->forceFill(['suspended_at' => null, 'suspended_reason' => null]);
                }
                $site->save();

                if (! $site->published) {
                    $site->publish();
                }
            }

            $settled = $locked;
        });

        // The receipt goes once, only for the call that really put them live.
        if ($settled) {
            PublishEmails::receipt($settled->fresh());
        }
    }
}
