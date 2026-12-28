<?php

namespace App\Http\Controllers\Api;

use App\Enums\ListingStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Listings\ProductListingRequest;
use App\Models\Listing;
use App\Models\SiteProduct;
use App\Services\Listings\ProductMarket;
use App\Support\Team;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The "Sell in the marketplace" switch on a product.
 *
 *   GET    /api/me/products/{id}/market   where it stands, and what is missing
 *   PUT    /api/me/products/{id}/market   switch on, or change the marketplace details
 *   DELETE /api/me/products/{id}/market   switch off
 */
class ProductMarketController extends Controller
{
    public function show(Request $request, int $id): JsonResponse
    {
        return $this->answer($request, $this->mine($request, $id));
    }

    public function update(ProductListingRequest $request, ProductMarket $market, int $id): JsonResponse
    {
        $this->mayList($request);
        $product = $request->product;
        $listing = ProductMarket::listingFor($product);

        abort_if($listing?->status === ListingStatus::Removed, 422, 'This product\'s ad was taken down, so it can\'t be listed again. Contact support.');
        abort_if($listing && ProductMarket::busy($listing), 422, 'Someone is buying this item right now. You can change these details when that order is finished.');
        if ($problems = ProductMarket::problems($product)) {
            // A sold-out product that is already listed can still have its details changed.
            if (! ($listing && count($problems) === 1 && $product->track_stock && ProductMarket::total($product) < 1)) {
                abort(422, $problems[0]);
            }
        }

        $market->publish(
            $product,
            array_merge($request->safe()->only(['condition', 'delivery', 'fits', 'contact_phone']), ['negotiable' => $request->boolean('negotiable'), 'specs' => $request->input('specs', [])]),
            $request->categoryModel(),
            $request->stateModel(),
            $request->cityModel(),
        );

        return $this->answer($request, $product);
    }

    public function destroy(Request $request, ProductMarket $market, int $id): JsonResponse
    {
        $this->mayList($request);
        $product = $this->mine($request, $id);
        $listing = ProductMarket::listingFor($product);
        abort_if($listing && ProductMarket::busy($listing), 422, 'Someone is buying this item right now. You can switch it off when that order is finished.');
        $market->withdraw($product);

        return $this->answer($request, $product);
    }

    private function mine(Request $request, int $id): SiteProduct
    {
        return SiteProduct::query()->where('user_id', $request->user()->id)->findOrFail($id);
    }

    /** Ads are posted in the owner's name, so only the owner or a manager may, with the same account checks as any ad. */
    private function mayList(Request $request): void
    {
        abort_if(! in_array(Team::acting(), [null, 'manager'], true), 403, 'Only the owner or a manager can list products in the marketplace.');
        abort_if(! $request->user()->isActive(), 403, 'Your account cannot post ads right now. Please contact support.');
        abort_if(! $request->user()->hasVerifiedEmail(), 403, 'Confirm your email address first.');
    }

    private function answer(Request $request, SiteProduct $product): JsonResponse
    {
        $listing = ProductMarket::listingFor($product);
        $listing?->load(['category.parent', 'state', 'city']);

        return response()->json(['data' => [
            'problems' => ProductMarket::problems($product),
            'listing' => $listing ? [
                'id' => $listing->id,
                'slug' => $listing->slug,
                'status' => $listing->status->value,
                'reason' => $listing->rejection_reason,
                'category' => $listing->category->slug,
                'root_category' => $listing->category->parent?->slug,
                'condition' => $listing->condition->value,
                'negotiable' => (bool) $listing->is_negotiable,
                'state' => $listing->state?->slug,
                'city' => $listing->city?->name,
                'delivery' => $listing->delivery_options ?: ['meetup'],
                'specs' => (object) ($listing->specs ?? []),
                'contactPhone' => $listing->contact_phone,
                'fits' => $listing->fits()->get()->map(fn ($f) => ['make' => $f->make, 'model' => $f->model, 'from' => $f->year_from, 'to' => $f->year_to])->values(),
            ] : null,
        ]]);
    }
}
