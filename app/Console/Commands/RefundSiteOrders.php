<?php

namespace App\Console\Commands;

use App\Services\Payments\SiteOrderRefunds;
use Illuminate\Console\Command;

/** Sends back the money for website orders owed a refund that could not be sent at once. Every 15 minutes. */
class RefundSiteOrders extends Command
{
    protected $signature = 'siteorders:refund';

    protected $description = 'Refund customers of website orders that were paid but could not be filled';

    public function handle(SiteOrderRefunds $refunds): int
    {
        $count = $refunds->retryDue();
        if ($count) {
            $this->info("Refunded {$count} website order(s).");
        }

        return self::SUCCESS;
    }
}
