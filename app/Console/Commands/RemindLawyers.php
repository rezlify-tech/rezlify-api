<?php

namespace App\Console\Commands;

use App\Models\LawyerProfile;
use App\Support\Emails;
use Illuminate\Console\Command;

/** A week before a lawyer's listing ends: remind them once. Runs daily. */
class RemindLawyers extends Command
{
    protected $signature = 'lawyers:remind';

    protected $description = 'Remind lawyers whose directory listing ends within a week';

    public function handle(): int
    {
        $today = now('Africa/Lagos')->startOfDay();
        $sent = 0;

        LawyerProfile::query()
            ->where('status', LawyerProfile::APPROVED)
            ->whereNull('reminded_at')
            ->whereDate('listed_until', '>=', $today->toDateString())
            ->whereDate('listed_until', '<=', $today->copy()->addDays(7)->toDateString())
            ->with('shop.user')
            ->each(function (LawyerProfile $p) use (&$sent) {
                Emails::lawyerEndingSoon($p);
                $p->forceFill(['reminded_at' => now()])->save();
                $sent++;
            });

        $this->info("Reminded {$sent} lawyer(s).");

        return self::SUCCESS;
    }
}
