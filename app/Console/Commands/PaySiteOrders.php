<?php

namespace App\Console\Commands;

use App\Services\Payments\SiteOrderPayouts;
use Illuminate\Console\Command;

/** Pays businesses for website orders customers paid online. Runs every 15 minutes (routes/console.php). */
class PaySiteOrders extends Command
{
    protected $signature = 'siteorders:payout';

    protected $description = 'Pay businesses for completed website orders that were paid online';

    public function handle(SiteOrderPayouts $payouts): int
    {
        $count = $payouts->releaseDue();
        if ($count) {
            $this->info("Tried {$count} website order payout(s).");
        }

        return self::SUCCESS;
    }
}
