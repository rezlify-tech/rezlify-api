<?php

namespace App\Console\Commands;

use App\Services\Bookings\BookingDeliveries;
use Illuminate\Console\Command;

/** Deletes delivery files that were uploaded but never handed over. */
class ClearDeliveryUploads extends Command
{
    protected $signature = 'bookings:clear-uploads';

    protected $description = 'Delete delivery uploads never handed over within a day';

    public function handle(BookingDeliveries $deliveries): int
    {
        $this->info('Deleted '.$deliveries->clearUnattached().' unused upload(s).');

        return self::SUCCESS;
    }
}
