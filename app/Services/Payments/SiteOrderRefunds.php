<?php

namespace App\Services\Payments;

use App\Models\SiteOrder;
use App\Support\Emails;

/** Sends customers their money back for website orders that could not be filled (cancelled after paying, or paid too late). */
class SiteOrderRefunds
{
    public function __construct(private Paystack $paystack) {}

    /** Refunds one order owed a refund. Returns true when Paystack accepted it; false means we will try again. */
    public function refund(SiteOrder $order): bool
    {
        if ($order->payment_status !== SiteOrder::REFUND_DUE || ! $order->payment_reference || (int) $order->amount_paid <= 0) {
            return false;
        }

        try {
            $this->paystack->refund($order->payment_reference, (int) $order->amount_paid);
        } catch (PaymentUnavailable $e) {
            report($e);

            return false;
        }

        // Only the first call that gets here counts, so the customer is told once.
        $changed = SiteOrder::query()->whereKey($order->id)->where('payment_status', SiteOrder::REFUND_DUE)
            ->update(['payment_status' => SiteOrder::REFUNDED, 'refunded_at' => now()]);
        if ($changed) {
            Emails::siteOrderRefunded($order->fresh());
        }

        return true;
    }

    /** Refunds that could not be sent yet (Paystack was down): tried again by the schedule. Returns how many went through. */
    public function retryDue(): int
    {
        $done = 0;
        SiteOrder::query()->where('payment_status', SiteOrder::REFUND_DUE)->whereNotNull('payment_reference')
            ->chunkById(100, function ($orders) use (&$done) {
                foreach ($orders as $order) {
                    $done += $this->refund($order) ? 1 : 0;
                }
            });

        return $done;
    }
}
