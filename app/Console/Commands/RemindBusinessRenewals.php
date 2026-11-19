<?php

namespace App\Console\Commands;

use App\Enums\ShopStatus;
use App\Models\Shop;
use App\Support\Emails;
use Illuminate\Console\Command;

/**
 * Emails approved businesses as their time runs out: 14 and 3 days before it ends,
 * when it ends, and when the grace days are over and their ads are hidden.
 * Each email is sent once per period. Runs daily (routes/console.php).
 */
class RemindBusinessRenewals extends Command
{
    protected $signature = 'businesses:remind';

    protected $description = 'Email businesses whose account is about to end, has ended, or whose ads are now hidden';

    public function handle(): int
    {
        if (! \App\Support\AppSettings::subscriptionsOn()) {
            $this->info('Business accounts are free for now: no reminders.');

            return self::SUCCESS;
        }
        $sent = 0;
        $graceDays = Shop::graceDays();

        Shop::query()
            ->with('user')
            ->where('status', ShopStatus::Active)
            ->whereNotNull('subscription_ends_at')
            ->where('subscription_ends_at', '<=', now()->addDays(14)->endOfDay())
            // Stop once the "hidden" email has had a week to land.
            ->where('subscription_ends_at', '>=', now()->subDays($graceDays + 7))
            ->chunkById(200, function ($shops) use (&$sent) {
                foreach ($shops as $shop) {
                    $stage = $this->stage($shop);
                    if ($stage === null) {
                        continue;
                    }

                    $key = $stage.'@'.$shop->subscription_ends_at->toDateString();
                    if ($shop->subscription_reminder === $key) {
                        continue;
                    }

                    Emails::businessRenewalReminder($shop, $stage);
                    $shop->forceFill(['subscription_reminder' => $key])->save();
                    $sent++;
                }
            });

        if ($sent) {
            $this->info("Sent {$sent} reminder(s).");
        }

        return self::SUCCESS;
    }

    /** Which email is due now, or null if none. */
    private function stage(Shop $shop): ?string
    {
        $end = $shop->subscription_ends_at;

        return match (true) {
            $shop->isLapsed() => 'hidden',
            $end->isPast() || $end->isToday() => 'ended',
            $end->lte(now()->addDays(3)->endOfDay()) => '3',
            $end->lte(now()->addDays(14)->endOfDay()) => '14',
            default => null,
        };
    }
}
