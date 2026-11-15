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
            'createdAt' => $this->resource->created_at->toIso8601String(),
        ]);
    }
}
