<?php

namespace App\Events;

use App\Models\Meeting;
use Illuminate\Broadcasting\PresenceChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;

/** The meeting is over (the host ended it, or time ran out). Everyone's call closes. */
class MeetingEnded implements ShouldBroadcastNow
{
    use Dispatchable;

    public function __construct(public Meeting $meeting) {}

    public function broadcastOn(): array
    {
        return [new PresenceChannel("meeting.{$this->meeting->code}")];
    }

    public function broadcastAs(): string
    {
        return 'meeting.ended';
    }

    public function broadcastWith(): array
    {
        return ['code' => $this->meeting->code, 'reason' => $this->meeting->end_reason];
    }
}
