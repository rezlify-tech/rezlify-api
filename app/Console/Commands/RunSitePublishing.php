<?php

namespace App\Console\Commands;

use App\Models\Site;
use App\Support\PublishEmails;
use App\Support\PublishingAccess;
use Illuminate\Console\Command;

/**
 * Keeps paid websites honest. Switches off a website a few days after its time ran out (paying brings it back), and emails the
 * owner 7 days before, when the time is up, and when it goes offline. Each email goes once per end date. Runs hourly.
 * Websites of free (team) accounts are never touched.
 */
class RunSitePublishing extends Command
{
    protected $signature = 'sitepublishing:run';

    protected $description = 'Switch off websites whose paid time has run out, and remind owners';

    public function handle(): int
    {
        // Nothing to switch off or remind about while paying to publish is off.
        if (! PublishingAccess::charging()) {
            return self::SUCCESS;
        }

        $paused = 0;
        $reminded = 0;

        Site::query()
            ->with('user')
            ->whereNotNull('published')
            ->whereNotNull('paid_until')
            ->whereNull('suspended_at')
            ->where('paid_until', '<=', now()->addDays(7)->toDateString())
            ->whereHas('user', fn ($q) => $q->where('publishing_free', false))
            ->chunkById(200, function ($sites) use (&$paused, &$reminded) {
                foreach ($sites as $site) {
                    $end = $site->paid_until;
                    $over = $end->copy()->endOfDay()->addDays(PublishingAccess::GRACE_DAYS);

                    if ($over->isPast()) {
                        $site->forceFill(['suspended_at' => now(), 'suspended_reason' => 'expired'])->save();
                        $paused++;
                        $stage = 'paused';
                    } elseif ($end->copy()->endOfDay()->isPast()) {
                        $stage = 'due';
                    } else {
                        $stage = '7';
                    }

                    $key = $stage.'@'.$end->toDateString();
                    if ($site->publish_reminder !== $key) {
                        PublishEmails::reminder($site, $stage);
                        $site->forceFill(['publish_reminder' => $key])->save();
                        $reminded++;
                    }
                }
            });

        if ($paused || $reminded) {
            $this->info("Switched off {$paused}, sent {$reminded} reminder(s).");
        }

        return self::SUCCESS;
    }
}
