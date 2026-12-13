<?php

namespace App\Console\Commands;

use App\Services\Payments\BookSalePayouts;
use Illuminate\Console\Command;

/** Pays authors for books readers bought. Runs every 15 minutes (routes/console.php). */
class PayBookSales extends Command
{
    protected $signature = 'booksales:payout';

    protected $description = 'Pay authors for book sales that are past their waiting time';

    public function handle(BookSalePayouts $payouts): int
    {
        $count = $payouts->releaseDue();
        if ($count) {
            $this->info("Tried {$count} book sale payout(s).");
        }

        return self::SUCCESS;
    }
}
