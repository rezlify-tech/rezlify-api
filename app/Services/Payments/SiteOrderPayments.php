<?php

namespace App\Services\Payments;

use App\Models\SiteOrder;
use App\Support\Emails;

/** Settles website orders: turns "customer paid on Paystack" into "order paid", exactly once. */
class SiteOrderPayments
{
    public function __construct(private Paystack $paystack) {}

    /**
     * Asks Paystack about an order still waiting for payment and settles it if the money arrived.
     * Safe to call any number of times, from the customer's page, the webhook or the expiry job.
     */
    public function sync(SiteOrder $order): SiteOrder
    {
        // An expired order is checked too: a payment can still arrive late, and then the customer is owed a refund.
        if (! in_array($order->payment_status, [SiteOrder::PENDING, SiteOrder::EXPIRED], true) || ! $order->payment_reference) {
            return $order;
        }

        $seen = $this->paystack->verify($order->payment_reference);
        if ($seen['status'] === 'success' && $seen['currency'] === 'NGN') {
            $this->settle($order, $seen['amount'], $seen['fees'] ?? 0);
        }

        return $order->fresh('items');
    }

    /** Marks it paid, and only the first time tells the owner and the customer. */
    public function settle(SiteOrder $order, int $amount, int $fees = 0): void
    {
        $result = $order->markPaid($amount, $fees);

        if ($result === SiteOrder::PAID) {
            Emails::siteOrderPlaced($order->fresh(['items', 'site.shop.user']), paid: true);
        } elseif ($result === SiteOrder::REFUND_DUE) {
            // Paid after the order had expired: the business can't fill it, so the money goes back to the customer.
            report(new \RuntimeException("Site order {$order->code} was paid after it expired. A refund is due (reference {$order->payment_reference})."));
        }
    }
}
