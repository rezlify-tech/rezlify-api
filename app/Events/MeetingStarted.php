<?php

namespace App\Events;

use App\Models\Meeting;
use Illuminate\Broadcasting\PresenceChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;

/** The second person joined: the clock is running. Everyone learns when it ends. */
class MeetingStarted implements ShouldBroadcastNow
{
    use Dispatchable;

    public function __construct(public Meeting $meeting) {}

    public function broadcastOn(): array
    {
        return [new PresenceChannel("meeting.{$this->meeting->code}")];
    }

    public function broadcastAs(): string
    {
        return 'meeting.started';
    }

    public function broadcastWith(): array
    {
        return ['code' => $this->meeting->code, 'endsAt' => $this->meeting->ends_at?->toIso8601String()];
    }
}
