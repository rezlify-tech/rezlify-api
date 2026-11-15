<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;

/**
 * A listing as moderators see it: the card data plus description, all photos,
 * risk flags, the seller's history and who reviewed it.
 *
 * @mixin \App\Models\Listing
 */
class ModerationListingResource extends ListingSummaryResource
{
    public function toArray(Request $request): array
    {
        $listing = $this->resource;
        $seller = $listing->user;
        $sellerAttributes = $seller->getAttributes();

        return array_merge(parent::toArray($request), [
            'status' => $listing->status->value,
            'description' => $listing->description,
            'photos' => $listing->photos->map(fn ($p) => ['url' => $p->url, 'width' => $p->width, 'height' => $p->height])->values(),
            'specs' => $listing->specs ?? [],
            'riskFlags' => $listing->risk_flags ?? [],
            'rejectionReason' => $listing->rejection_reason,
            'createdAt' => $listing->created_at->toIso8601String(),
            'reviewedAt' => $listing->reviewed_at?->toIso8601String(),
            'reviewedBy' => $listing->reviewer?->name,
            'seller' => array_merge(parent::toArray($request)['seller'], [
                'email' => $seller->email,
                'phone' => $seller->phone,
                'memberSince' => $seller->created_at?->toIso8601String(),
                'totalListings' => (int) ($sellerAttributes['listings_count'] ?? 0),
                'rejectedListings' => (int) ($sellerAttributes['rejected_listings_count'] ?? 0),
                'status' => $seller->status->value,
            ]),
        ]);
    }
}
