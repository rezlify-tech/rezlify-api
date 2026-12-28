<?php

namespace App\Http\Resources;

use App\Support\ListingPresenter;
use Illuminate\Http\Request;

/**
 * Everything the item page needs. Matches the website's ListingDetail type.
 *
 * @mixin \App\Models\Listing
 */
class ListingDetailResource extends ListingSummaryResource
{
    public function toArray(Request $request): array
    {
        $base = parent::toArray($request);
        $listing = $this->resource;
        $seller = $listing->user;
        $sellerAttributes = $seller->getAttributes();

        return array_merge($base, [
            'description' => $listing->description,
            'photos' => $listing->photos->map(fn ($p) => [
                'url' => $p->url,
                'width' => $p->width,
                'height' => $p->height,
                'blurhash' => $p->blurhash,
            ])->values(),
            'specs' => ListingPresenter::specRows($listing),
            // Property: the fees on top of the price (kobo), for the costs table.
            'fees' => collect(\App\Support\Property::FEES)->mapWithKeys(fn ($k) => [$k => max(0, (int) ($listing->specs[$k] ?? 0)) * 100])->filter(),
            'viewsCount' => (int) $listing->views_count,
            'deliveryOptions' => $listing->delivery_options ?: ['meetup'],
            // Vehicles and parts: no payment here, and the number itself is asked for separately.
            'chatOnly' => \App\Support\ChatOnly::is($listing),
            'hasPhone' => (bool) $listing->contact_phone,
            'fits' => $listing->fits()->get()->map(fn ($f) => ['make' => $f->make, 'model' => $f->model, 'from' => $f->year_from, 'to' => $f->year_to])->values(),
            // Sizes to pick from, each with how many are left; null when it has none.
            'sizes' => \App\Services\Listings\ProductMarket::sizes($listing),
            // Building materials: how many can be ordered at once, and what each one is (bag, trip…).
            'bulk' => \App\Support\BulkBuy::is($listing)
                ? ['max' => max(0, min((int) $listing->quantity, \App\Support\BulkBuy::BULK)), 'unit' => $listing->specs['unit'] ?? null]
                : null,
            'status' => $listing->status->value,
            // Food: hidden from lists once past this date, and can't be bought.
            'bestBefore' => $listing->best_before?->toDateString(),
            'isPastBestBefore' => $listing->isPastBestBefore(),
            'seller' => array_merge($base['seller'], [
                'memberSince' => $seller->created_at?->toIso8601String(),
                'activeListings' => (int) ($sellerAttributes['active_listings_count'] ?? 0),
                'city' => $seller->city?->name ?? $listing->city->name,
                'state' => $seller->state?->name ?? $listing->state->name,
                'shopSlug' => $base['shop']['slug'] ?? null,
            ]),
        ]);
    }
}
