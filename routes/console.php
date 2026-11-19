<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

/*
| Buy now (escrow). On the server, one cron line runs all of these:
|   * * * * * cd /path/to/rezlify-api && php artisan schedule:run >> /dev/null 2>&1
| Locally: php artisan schedule:work
*/
Schedule::command('orders:expire')->everyMinute()->withoutOverlapping();
Schedule::command('orders:release-due')->everyFiveMinutes()->withoutOverlapping();
Schedule::command('payouts:retry')->everyFifteenMinutes()->withoutOverlapping();

// Business accounts: renewal reminders, and the "ads hidden" email when the grace days are over.
Schedule::command('businesses:remind')->dailyAt('09:00')->timezone('Africa/Lagos')->withoutOverlapping();

// Bookings: close requests artisans didn't answer in time.
Schedule::command('bookings:expire')->everyFifteenMinutes()->withoutOverlapping();
Schedule::command('bookings:release-due')->everyFiveMinutes()->withoutOverlapping();
