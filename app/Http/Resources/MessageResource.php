<?php

namespace App\Http\Resources;

use App\Support\ImageStore;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin \App\Models\Message
 */
class MessageResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $meta = $this->meta ?? [];

        return [
            'id' => $this->id,
            'type' => $this->type->value,
            'body' => $this->body,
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
            'senderId' => $this->sender_id,
            'isMine' => $this->sender_id === $request->user()?->id,
            // Shown as a safety warning to the person receiving it.
            'flagged' => (bool) $this->flagged,
            'createdAt' => $this->created_at->toIso8601String(),
        ];
    }
}
