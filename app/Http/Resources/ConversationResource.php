<?php

namespace App\Http\Resources;

use App\Enums\ListingStatus;
use App\Support\MessagePayload;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Str;

/**
 * A conversation from the signed-in user's side: the ad, the other person,
 * the last message and whether there's anything unread.
 * Load with: listing.coverPhoto, post.photos, post.shop, buyer, seller, latestMessage.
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
            // Started from a feed post instead of an ad.
            'post' => $this->post ? [
                'id' => $this->post->id,
                'excerpt' => $this->post->body ? Str::limit($this->post->body, 90) : 'Photo post',
                'photoUrl' => $this->post->photos->first()?->url(),
                'byBusiness' => $this->post->shop?->name,
                'isMine' => $this->post->user_id === $me->id,
            ] : null,
            'about' => $this->post_id !== null ? 'post' : ($this->listing_id !== null ? 'listing' : 'none'),
            'otherUser' => [
                'id' => $other->id,
                'name' => $other->name,
                'avatarUrl' => $other->avatar_url,
                'isVerified' => $other->isVerified(),
                'lastSeenAt' => $other->last_seen_at?->toIso8601String(),
            ],
            'lastMessage' => $last ? [
                'preview' => MessagePayload::preview($last),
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
