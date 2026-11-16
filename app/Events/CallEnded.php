<?php

namespace App\Events;

use App\Models\Call;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;

/** The call is over (hung up, declined, cancelled or not answered). Stops ringing everywhere. */
class CallEnded implements ShouldBroadcastNow
{
    use Dispatchable;

    public function __construct(public Call $call) {}

    public function broadcastOn(): array
    {
        return [
            new PrivateChannel("call.{$this->call->id}"),
            new PrivateChannel("user.{$this->call->caller_id}"),
            new PrivateChannel("user.{$this->call->callee_id}"),
        ];
    }

    public function broadcastAs(): string
    {
        return 'call.ended';
    }

    public function broadcastWith(): array
    {
        return [
            'callId' => $this->call->id,
            'status' => $this->call->status->value,
            'reason' => $this->call->end_reason,
            'durationSeconds' => $this->call->duration_seconds,
        ];
    }
}
