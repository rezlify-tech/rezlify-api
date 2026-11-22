<?php

namespace App\Console\Commands;

use App\Models\Site;
use Illuminate\Console\Command;

/**
 * Hourly: frees names held for pages that were never sent for review (after 12 hours; the draft
 * is kept and they can choose a name again), and old addresses that have stopped forwarding.
 */
class TidySites extends Command
{
    protected $signature = 'sites:tidy';

    protected $description = 'Release unused webpage names and expired forwarding addresses';

    public function handle(): int
    {
        $released = Site::query()
            ->whereNotNull('name')
            ->whereNull('submitted_at')
            ->whereNull('published_at')
            ->where('name_held_until', '<', now())
            ->update(['name' => null, 'name_held_until' => null]);

        $forwards = Site::query()
            ->whereNotNull('previous_name')
            ->where('previous_name_until', '<', now())
            ->update(['previous_name' => null, 'previous_name_until' => null]);

        $this->info("Released {$released} name(s) and {$forwards} old address(es).");

        return self::SUCCESS;
    }
}
