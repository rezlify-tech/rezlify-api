<?php

namespace App\Console\Commands;

use App\Services\Orders\OrderService;
use Illuminate\Console\Command;

/**
 * Cancels Buy now orders that weren't paid in time and puts the items back on sale.
 * Runs every minute (routes/console.php).
 */
class ExpireOrders extends Command
{
    protected $signature = 'orders:expire';

    protected $description = 'Cancel unpaid orders past their time limit and release the items';

    public function handle(OrderService $orders): int
    {
        $count = $orders->expireStale();
        if ($count) {
            $this->info("Closed {$count} unpaid order(s).");
        }

        return self::SUCCESS;
    }
}
