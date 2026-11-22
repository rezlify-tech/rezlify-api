<?php

namespace App\Console\Commands;

use App\Http\Controllers\Api\MeetingController;
use App\Models\Meeting;
use Illuminate\Console\Command;

/** Ends meetings whose time is up, and closes ones nobody joined. */
class CloseMeetings extends Command
{
    protected $signature = 'meetings:close';

    protected $description = 'End video meetings that ran out of time or that nobody joined';

    public function handle(): int
    {
        $count = 0;
        Meeting::query()->due()->each(function (Meeting $m) use (&$count) {
            MeetingController::close($m, $m->counted_at ? 'time' : 'unused');
            $count++;
        });

        $this->info("Closed {$count} meeting(s).");

        return self::SUCCESS;
    }
}
