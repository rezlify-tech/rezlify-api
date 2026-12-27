<?php

namespace App\Console\Commands;

use App\Services\Orders\OrderSettlement;
use Illuminate\Console\Command;

/**
 * Tries again to send money to sellers whose payout failed (bank down, provider error).
 * Runs every 15 minutes (routes/console.php).
 */
class RetryPayouts extends Command
{
    protected $signature = 'payouts:retry';

    protected $description = 'Retry failed seller payouts';

    public function handle(OrderSettlement $settlement): int
    {
        app(\App\Services\Payments\BuyNowPayments::class)->tidy();
        $count = $settlement->retryFailedPayouts();
        if ($count) {
            $this->info("Retried {$count} payout(s).");
        }

        return self::SUCCESS;
    }
}
