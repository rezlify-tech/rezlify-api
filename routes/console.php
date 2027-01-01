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

// Website orders: cancel the ones customers never paid for.
Schedule::command('siteorders:expire')->everyFiveMinutes()->withoutOverlapping();
// ...and pay the businesses for paid orders that are done (also retries failed transfers).
Schedule::command('siteorders:payout')->everyFifteenMinutes()->withoutOverlapping();
Schedule::command('booksales:payout')->everyFifteenMinutes()->withoutOverlapping();
// ...and send customers their money back when an order they paid for could not be filled.
Schedule::command('siteorders:refund')->everyFifteenMinutes()->withoutOverlapping();
Schedule::command('siteenquiries:remind')->everyFifteenMinutes()->withoutOverlapping();

// Business accounts: renewal reminders, and the "ads hidden" email when the grace days are over.
Schedule::command('businesses:remind')->dailyAt('09:00')->timezone('Africa/Lagos')->withoutOverlapping();
Schedule::command('lawyers:remind')->dailyAt('09:10')->timezone('Africa/Lagos')->withoutOverlapping();
Schedule::command('gallerypacks:remind')->dailyAt('09:20')->timezone('Africa/Lagos')->withoutOverlapping();
// Websites: switch off the ones whose paid time ran out, and remind owners before and after.
Schedule::command('sitepublishing:run')->hourly()->withoutOverlapping();

// Bookings: close requests artisans didn't answer in time.
Schedule::command('bookings:expire')->everyFifteenMinutes()->withoutOverlapping();
Schedule::command('bookings:release-due')->everyFiveMinutes()->withoutOverlapping();
Schedule::command('bookings:clear-uploads')->hourly()->withoutOverlapping();

// Staff hear about payouts that failed or are stuck, once each.
Schedule::command('money:alert')->everyTenMinutes()->withoutOverlapping();
Schedule::command('meetings:close')->everyMinute()->withoutOverlapping();
Schedule::command('meetings:remind')->everyMinute()->withoutOverlapping();

// Rankings: lock in last month's No. 1 artisans (and last year's in January). Daily, so a missed run catches up.
Schedule::command('rankings:award')->dailyAt('00:20')->timezone('Africa/Lagos')->withoutOverlapping();

// Promotional emails: start scheduled ones and send the next small batch (stays under the daily limit).
Schedule::command('property:check')->dailyAt('09:30')->timezone('Africa/Lagos')->withoutOverlapping();
Schedule::command('mailing:run')->everyMinute()->withoutOverlapping();

// Event tickets: confirm payments, send refunds and pay organisers.
// Rezlify AI monthly plans: charge saved cards, and remind those who pay by hand.
Schedule::command('rezai:renew')->hourly()->withoutOverlapping();
Schedule::command('eventtickets:run')->everyFiveMinutes()->withoutOverlapping();

Schedule::command('sponsor:remind')->dailyAt('10:00')->timezone('Africa/Lagos');
