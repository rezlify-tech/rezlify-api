<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One review (Buy now order or artisan booking). Only the reviewer's first name and last initial are shown publicly.
 *
 * @mixin \App\Models\Review
 */
class ReviewResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $reviewer = $this->reviewer;
        $parts = preg_split('/\s+/', trim((string) $reviewer?->name)) ?: [];
        $shortName = trim(($parts[0] ?? 'Buyer').' '.(isset($parts[1]) ? mb_substr($parts[1], 0, 1).'.' : ''));

        $listing = $this->relationLoaded('order') && $this->order?->relationLoaded('listing') ? $this->order->listing : null;
        $booking = $this->relationLoaded('booking') ? $this->booking : null;

        return [
            'id' => $this->id,
            'rating' => $this->rating,
            'comment' => $this->comment,
            'reviewer' => [
                'name' => $shortName,
                'avatarUrl' => $reviewer?->avatar_url,
            ],
            'item' => $listing ? ['title' => $listing->title, 'slug' => $listing->slug, 'id' => $listing->id] : null,
            // Reviews of an artisan's work: which service, and photos of the finished job.
            'service' => $booking ? ['trade' => $booking->tradeName()] : null,
            'photos' => $this->relationLoaded('photos')
                ? $this->photos->map(fn ($p) => ['url' => $p->url(), 'width' => $p->width, 'height' => $p->height])->values()
                : [],
            'reply' => $this->seller_reply,
            'repliedAt' => $this->replied_at?->toIso8601String(),
            'createdAt' => $this->created_at->toIso8601String(),
            'updatedAt' => $this->updated_at->toIso8601String(),
        ];
    }
}
