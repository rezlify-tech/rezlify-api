<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;

/**
 * A listing in the seller's own "My ads" list: the card data plus its status.
 *
 * @mixin \App\Models\Listing
 */
class MyListingResource extends ListingSummaryResource
{
    public function toArray(Request $request): array
    {
        return array_merge(parent::toArray($request), [
            'status' => $this->resource->status->value,
            'rejectionReason' => $this->resource->rejection_reason,
            'viewsCount' => (int) $this->resource->views_count,
            // Property: the fee still to pay (naira), and whether we are asking if it is still available.
            'feeDue' => $this->extra('fee_due') === null ? null : intdiv((int) $this->extra('fee_due'), 100),
            'sponsoredUntil' => $this->extra('boosted_until') !== null && $this->resource->isBoosted() ? $this->resource->boosted_until->toIso8601String() : null,
            'sponsorReach' => $this->extra('sponsor_reach'),
            'sponsoredViews' => $this->extra('sponsor_views_from') === null ? null : max(0, (int) $this->resource->views_count - (int) $this->extra('sponsor_views_from')),
            'askingStillAvailable' => $this->extra('asked_at') !== null && $this->resource->status->value !== 'sold',
            'createdAt' => $this->resource->created_at->toIso8601String(),
        ]);
    }
}
