<?php

namespace App\Events;

use App\Models\Call;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;

/** The other person picked up: the caller starts connecting the voice line. */
class CallAccepted implements ShouldBroadcastNow
{
    use Dispatchable;

    public function __construct(public Call $call) {}

    public function broadcastOn(): array
    {
        return [
            new PrivateChannel("call.{$this->call->id}"),
            // The callee's other tabs stop ringing.
            new PrivateChannel("user.{$this->call->callee_id}"),
        ];
    }

    public function broadcastAs(): string
    {
        return 'call.accepted';
    }

    public function broadcastWith(): array
    {
        return ['callId' => $this->call->id, 'answeredAt' => $this->call->answered_at?->toIso8601String()];
    }
}
