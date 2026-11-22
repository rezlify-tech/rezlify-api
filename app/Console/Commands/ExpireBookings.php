<?php

namespace App\Console\Commands;

use App\Models\Booking;
use App\Support\Emails;
use Illuminate\Console\Command;

/** Closes booking requests nobody answered in time, and tells the customer. */
class ExpireBookings extends Command
{
    protected $signature = 'bookings:expire';

    protected $description = 'Close booking requests the artisan did not answer in time';

    public function handle(): int
    {
        $count = 0;
        Booking::overdue()->with(['shop', 'customer'])->chunkById(100, function ($bookings) use (&$count) {
            foreach ($bookings as $booking) {
                // Only if it's still waiting (the artisan may answer at the same moment).
                $closed = Booking::whereKey($booking->id)->where('status', Booking::REQUESTED)->update(['status' => Booking::EXPIRED]);
                if ($closed) {
                    $booking->status = Booking::EXPIRED;
                    Emails::bookingExpired($booking);
                    $count++;
                }
            }
        });

        // Package orders never paid for: close them after a while, so they don't block new orders.
        $stale = Booking::query()
            ->where('status', Booking::QUOTED)
            ->whereNotNull('service_package_id')
            ->where('invoiced_at', '<', now()->subDays(Booking::UNPAID_PACKAGE_DAYS))
            ->update(['status' => Booking::CANCELLED, 'cancelled_at' => now()]);

        $this->info("Closed {$count} unanswered booking request(s) and {$stale} unpaid package order(s).");

        return self::SUCCESS;
    }
}
