<?php

namespace App\Console\Commands;

use App\Models\SiteOrder;
use App\Services\Payments\SiteOrderPayments;
use Illuminate\Console\Command;

/** Cancels website orders the customer never paid for, and puts their stock back. */
class ExpireSiteOrders extends Command
{
    protected $signature = 'siteorders:expire';

    protected $description = 'Cancel website orders that were not paid in time';

    public function handle(SiteOrderPayments $payments): int
    {
        $cancelled = 0;

        SiteOrder::query()
            ->where('payment_status', SiteOrder::PENDING)
            ->where('payment_expires_at', '<', now())
            ->chunkById(100, function ($orders) use ($payments, &$cancelled) {
                foreach ($orders as $order) {
                    // The customer may have paid and the notice got lost: ask Paystack before giving up.
                    $order = $payments->sync($order);
                    if ($order->payment_status === SiteOrder::PENDING && $order->expireUnpaid()) {
                        $cancelled++;
                    }
                }
            });

        $this->info("Cancelled {$cancelled} unpaid website order(s).");

        return self::SUCCESS;
    }
}
