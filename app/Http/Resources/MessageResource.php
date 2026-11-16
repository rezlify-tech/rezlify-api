<?php

namespace App\Http\Resources;

use App\Support\MessagePayload;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin \App\Models\Message
 */
class MessageResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $me = $request->user();

        return MessagePayload::make($this->resource) + [
            'isMine' => $this->sender_id === $me?->id,
            // Shows "Delete" in the menu for your own recent messages.
            'canDelete' => $me ? $this->resource->canBeUnsentBy($me) : false,
        ];
    }
}
