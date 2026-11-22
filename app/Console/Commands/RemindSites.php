<?php

namespace App\Console\Commands;

use App\Models\Site;
use App\Support\Emails;
use Illuminate\Console\Command;

/** Daily: tells owners their webpage is about to end (7 days before, then the day before). */
class RemindSites extends Command
{
    protected $signature = 'sites:remind';

    protected $description = 'Remind businesses before their webpage subscription ends';

    public function handle(): int
    {
        $today = now('Africa/Lagos')->startOfDay();
        $sent = 0;

        Site::query()
            ->with('shop.user')
            ->whereNull('suspended_at')
            ->endingBy($today->copy()->addDays(7)->toDateString())
            ->where('paid_until', '>=', $today->toDateString())
            ->whereDoesntHave('pendingPayment')
            ->each(function (Site $site) use ($today, &$sent) {
                $days = (int) $today->diffInDays($site->paid_until->copy()->startOfDay());
                // 7-day note once; the last-day note once, after that.
                $stage = $days <= 1 ? 1 : 7;
                $already = $site->reminded_at && ($stage === 7 || $site->reminded_at->gte($site->paid_until->copy()->subDays(2)));
                if ($already) {
                    return;
                }
                Emails::siteEndingSoon($site, $stage);
                $site->forceFill(['reminded_at' => now()])->save();
                $sent++;
            });

        $this->info("Sent {$sent} reminder(s).");

        return self::SUCCESS;
    }
}
