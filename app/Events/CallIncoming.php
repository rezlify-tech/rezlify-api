<?php

namespace App\Events;

use App\Models\Call;
use App\Models\User;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;

/** Rings the person being called, wherever they are on the website. */
class CallIncoming implements ShouldBroadcastNow
{
    use Dispatchable;

    public function __construct(public Call $call, public User $caller, public ?string $listingTitle) {}

    public function broadcastOn(): array
    {
        return [new PrivateChannel("user.{$this->call->callee_id}")];
    }

    public function broadcastAs(): string
    {
        return 'call.incoming';
    }

    public function broadcastWith(): array
    {
        return [
            'callId' => $this->call->id,
            'conversationId' => $this->call->conversation_id,
            'listingTitle' => $this->listingTitle,
            'caller' => [
                'id' => $this->caller->id,
                'name' => $this->caller->name,
                'avatarUrl' => $this->caller->avatar_url,
                'isVerified' => $this->caller->isVerified(),
            ],
            'expiresAt' => $this->call->created_at->copy()->addSeconds(Call::RING_SECONDS)->toIso8601String(),
        ];
    }
}
