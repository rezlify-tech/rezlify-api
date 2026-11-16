<?php

namespace App\Console\Commands;

use App\Services\Orders\OrderSettlement;
use Illuminate\Console\Command;

/**
 * Pays sellers for orders handed over where the buyer reported no problem in time.
 * Runs every 5 minutes (routes/console.php).
 */
class ReleaseDueOrders extends Command
{
    protected $signature = 'orders:release-due';

    protected $description = 'Release escrow for handed-over orders whose time to report a problem has passed';

    public function handle(OrderSettlement $settlement): int
    {
        $count = $settlement->releaseDue();
        if ($count) {
            $this->info("Released {$count} order(s).");
        }

        return self::SUCCESS;
    }
}
