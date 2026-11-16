<?php

namespace App\Events;

use App\Models\Message;
use App\Support\ImageStore;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * A new chat message. Goes to the open chat (conversation.{id}) and to both
 * people's personal channel (user.{id}) so their inbox and badge update.
 */
class MessageSent implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets;

    public function __construct(public Message $message, public string $buyerId, public string $sellerId) {}

    public function broadcastOn(): array
    {
        return [
            new PrivateChannel("conversation.{$this->message->conversation_id}"),
            new PrivateChannel("user.{$this->buyerId}"),
            new PrivateChannel("user.{$this->sellerId}"),
        ];
    }

    public function broadcastAs(): string
    {
        return 'message.sent';
    }

    /** Same shape as MessageResource, minus "isMine" (each browser works that out from senderId). */
    public function broadcastWith(): array
    {
        $m = $this->message;
        $meta = $m->meta ?? [];

        return [
            'conversationId' => $m->conversation_id,
            'message' => [
                'id' => $m->id,
                'type' => $m->type->value,
                'body' => $m->body,
                'image' => isset($meta['path']) ? [
                    'url' => ImageStore::url($meta['path']),
                    'width' => $meta['width'] ?? null,
                    'height' => $meta['height'] ?? null,
                ] : null,
                // Voice call notes: "Missed voice call", "Voice call · 02:34".
                'call' => ($meta['kind'] ?? null) === 'call' ? [
                    'status' => $meta['status'] ?? null,
                    'durationSeconds' => (int) ($meta['durationSeconds'] ?? 0),
                    'callerId' => $meta['callerId'] ?? null,
                ] : null,
                'senderId' => $m->sender_id,
                'flagged' => (bool) $m->flagged,
                'createdAt' => $m->created_at->toIso8601String(),
            ],
        ];
    }
}
