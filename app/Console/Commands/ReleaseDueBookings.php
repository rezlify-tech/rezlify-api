<?php

namespace App\Console\Commands;

use App\Services\Bookings\BookingMoney;
use Illuminate\Console\Command;

/** Pays artisans whose jobs were marked done and nobody reported a problem in time; retries failed payouts. */
class ReleaseDueBookings extends Command
{
    protected $signature = 'bookings:release-due';

    protected $description = 'Pay artisans for finished jobs once the time to report a problem is over';

    public function handle(BookingMoney $money): int
    {
        app(\App\Services\Payments\BookingPayments::class)->tidy();
        $count = $money->releaseDue();
        $this->info("Released {$count} booking(s).");

        return self::SUCCESS;
    }
}
