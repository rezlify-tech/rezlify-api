<?php

namespace App\Console\Commands;

use App\Models\Meeting;
use App\Models\User;
use App\Support\Emails;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;

/**
 * Reminders for scheduled meetings, by email, each sent once:
 *   day   at 8am on the day, for meetings made a day or more ahead (and more than an hour away)
 *   soon  15 minutes before, unless the meeting was made less than 20 minutes ahead
 * Goes to the host and, for a meeting about a booking, the other person on the booking.
 * Ended or cancelled meetings aren't reminded.
 */
class RemindMeetings extends Command
{
    public const SOON_MINUTES = 15;

    public const DAY_HOUR = 8;

    protected $signature = 'meetings:remind';

    protected $description = 'Email reminders for scheduled video meetings';

    public function handle(): int
    {
        $sent = $this->soon() + $this->day();
        $this->info("Sent {$sent} reminder(s).");

        return self::SUCCESS;
    }

    private function soon(): int
    {
        $count = 0;
        Meeting::query()
            ->where('kind', Meeting::SCHEDULED)
            ->where('status', Meeting::OPEN)
            ->whereNull('soon_reminded_at')
            ->whereBetween('scheduled_for', [now()->subMinutes(2), now()->addMinutes(self::SOON_MINUTES)])
            ->with(['host', 'booking.shop'])
            ->each(function (Meeting $m) use (&$count) {
                // Claim it first, so a reminder never goes out twice.
                if (! Meeting::whereKey($m->id)->whereNull('soon_reminded_at')->update(['soon_reminded_at' => now()])) {
                    return;
                }
                // Made just before it starts: they already know.
                if ($m->created_at->gt($m->scheduled_for->copy()->subMinutes(self::SOON_MINUTES + 5))) {
                    return;
                }
                $count += $this->send($m, 'soon');
            });

        return $count;
    }

    private function day(): int
    {
        $lagos = now('Africa/Lagos');
        if ($lagos->hour < self::DAY_HOUR) {
            return 0;
        }
        $dayStart = $lagos->copy()->startOfDay()->utc();
        $dayEnd = $lagos->copy()->endOfDay()->utc();

        $count = 0;
        Meeting::query()
            ->where('kind', Meeting::SCHEDULED)
            ->where('status', Meeting::OPEN)
            ->whereNull('day_reminded_at')
            ->whereBetween('scheduled_for', [now()->addHour(), $dayEnd])
            ->where('scheduled_for', '>=', $dayStart)
            // Made before today: a "you have a meeting today" note is useful.
            ->where('created_at', '<', $dayStart)
            ->with(['host', 'booking.shop'])
            ->each(function (Meeting $m) use (&$count) {
                if (! Meeting::whereKey($m->id)->whereNull('day_reminded_at')->update(['day_reminded_at' => now()])) {
                    return;
                }
                $count += $this->send($m, 'day');
            });

        return $count;
    }

    private function send(Meeting $meeting, string $stage): int
    {
        $people = $this->people($meeting);
        foreach ($people as $user) {
            Emails::meetingReminder($meeting, $user, $stage);
        }

        return $people->count();
    }

    /** @return Collection<int, User> */
    private function people(Meeting $meeting): Collection
    {
        $ids = collect([$meeting->host_id]);
        if ($meeting->booking) {
            $ids->push($meeting->booking->customer_id, $meeting->booking->shop?->user_id);
        }

        return User::whereIn('id', $ids->filter()->unique()->values())->get();
    }
}
