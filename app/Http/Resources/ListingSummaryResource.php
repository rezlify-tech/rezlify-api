<?php

namespace App\Http\Resources;

use App\Support\ListingPresenter;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A listing as shown on cards and in search results. Matches the website's ListingSummary type.
 * Load with Listing::SUMMARY_RELATIONS and withCount('photos').
 *
 * @mixin \App\Models\Listing
 */
class ListingSummaryResource extends JsonResource
{
    /** Read an attribute that may not have been selected, without tripping strict mode. */
    protected function extra(string $key, mixed $default = null): mixed
    {
        $attributes = $this->resource->getAttributes();

        return array_key_exists($key, $attributes) ? $attributes[$key] : $default;
    }

    public function toArray(Request $request): array
    {
        $listing = $this->resource;
        $cover = $listing->coverPhoto;
        $seller = $listing->user;
        // Only approved businesses that are up to date show their name and badge on ads.
        $shop = $listing->shop?->isLive() ? $listing->shop : null;

        return [
            'id' => $listing->id,
            'slug' => $listing->slug,
            'title' => $listing->title,
            'price' => (int) $listing->price,
            'isNegotiable' => (bool) $listing->is_negotiable,
            'condition' => $listing->condition->value,
            // What this category calls it, e.g. "Thrift / okrika" for clothes.
            'conditionLabel' => $listing->category->conditionOptions()[$listing->condition->value] ?? $listing->condition->label(),
            'brand' => $listing->specs['brand'] ?? null,
            'highlights' => ListingPresenter::highlights($listing),
            'category' => ['name' => $listing->category->name, 'slug' => $listing->category->slug],
            'location' => ['city' => $listing->city->name, 'state' => $listing->state->name],
            'photo' => $cover ? [
                'url' => $cover->url,
                'width' => $cover->width,
                'height' => $cover->height,
                'blurhash' => $cover->blurhash,
            ] : null,
            'photoCount' => (int) $this->extra('photos_count', 0),
            'isBoosted' => $listing->isBoosted(),
            'canBuyNow' => $listing->canBuyNow(),
            // Property: how often the price is paid, and everything it takes to move in (kobo).
            'priceUnit' => \App\Support\Property::priceUnit($listing->category->slug),
            'totalCost' => $this->extra('total_cost') === null ? null : (int) $this->extra('total_cost'),
            // Still has stock (it may be in stock but not payable online, e.g. the seller isn't verified yet).
            'inStock' => $listing->isActive() && (int) $listing->quantity > 0 && ! $listing->isPastBestBefore(),
            'isSaved' => (bool) $this->extra('is_saved', false),
            'publishedAt' => ($listing->published_at ?? $listing->created_at)->toIso8601String(),
            'seller' => [
                'id' => $seller->id,
                'name' => $seller->name,
                'avatarUrl' => $seller->avatar_url,
                'isVerified' => $seller->isVerified(),
                'ratingAvg' => (float) $seller->rating_avg,
                'ratingCount' => (int) $seller->rating_count,
            ],
            'shop' => $shop ? [
                'name' => $shop->name,
                'slug' => $shop->slug,
                'isCacVerified' => $shop->cac_verified_at !== null,
            ] : null,
        ];
    }
}
