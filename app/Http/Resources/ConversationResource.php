<?php

namespace App\Http\Resources;

use App\Enums\ListingStatus;
use App\Enums\MessageType;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A conversation from the signed-in user's side: the ad, the other person,
 * the last message and whether there's anything unread.
 * Load with: listing.coverPhoto, buyer, seller, latestMessage.
 *
 * @mixin \App\Models\Conversation
 */
class ConversationResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $me = $request->user();
        $iAmBuyer = $this->buyer_id === $me->id;
        $other = $iAmBuyer ? $this->seller : $this->buyer;
        $listing = $this->listing;
        $last = $this->latestMessage;

        return [
            'id' => $this->id,
            'role' => $iAmBuyer ? 'buying' : 'selling',
            'listing' => $listing ? [
                'id' => $listing->id,
                'slug' => $listing->slug,
                'title' => $listing->title,
                'price' => (int) $listing->price,
                'status' => $listing->trashed() ? 'removed' : $listing->status->value,
                'isAvailable' => ! $listing->trashed() && $listing->status === ListingStatus::Active,
                'photoUrl' => $listing->coverPhoto?->url,
            ] : null,
            'otherUser' => [
                'id' => $other->id,
                'name' => $other->name,
                'avatarUrl' => $other->avatar_url,
                'isVerified' => $other->isVerified(),
                'lastSeenAt' => $other->last_seen_at?->toIso8601String(),
            ],
            'lastMessage' => $last ? [
                'preview' => match ($last->type) {
                    MessageType::Image => 'Photo',
                    default => mb_strimwidth((string) $last->body, 0, 90, '…'),
                },
                'isMine' => $last->sender_id === $me->id,
                'createdAt' => $last->created_at->toIso8601String(),
            ] : null,
            'unread' => $this->hasUnreadFor($me),
            // The other person has read every message up to this ID (for "Seen").
            'theirLastReadId' => $this->lastReadIdOf($other->id),
            'iBlockedThem' => (bool) ($this->resource->getAttributes()['i_blocked_them'] ?? false),
            'updatedAt' => ($this->last_message_at ?? $this->created_at)->toIso8601String(),
        ];
    }
}
