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

        $this->info("Closed {$count} unanswered booking request(s).");

        return self::SUCCESS;
    }
}
