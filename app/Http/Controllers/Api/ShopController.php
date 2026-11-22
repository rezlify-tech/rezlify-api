<?php

namespace App\Http\Controllers\Api;

use App\Enums\ListingStatus;
use App\Http\Controllers\Controller;
use App\Http\Resources\ListingSummaryResource;
use App\Http\Resources\ReviewResource;
use App\Models\Category;
use App\Models\Review;
use App\Models\Shop;
use App\Services\Artisans\Awards;
use App\Services\Artisans\Rankings;
use App\Services\Listings\ListingSearch;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * A business's public page: its shop photos, where to find it, and its live ads.
 * Only approved businesses have one. The CAC document and number stay private.
 */
class ShopController extends Controller
{
    /** GET /api/shops/{slug}?sort=&page= (public) */
    public function show(Request $request, ListingSearch $search, Rankings $rankings, string $slug): JsonResponse
    {
        $shop = Shop::query()
            ->with(['photos', 'state', 'city', 'user'])
            ->withCount(['listings as active_listings_count' => fn ($q) => $q->where('status', ListingStatus::Active)])
            ->where('slug', $slug)
            ->first();

        $viewer = $request->user('sanctum');
        $isOwner = $shop && $viewer && $viewer->id === $shop->user_id;

        // The owner can still open their page after it lapses (to see what buyers are missing).
        if (! $shop || ! $shop->user?->isActive() || ! ($shop->isLive() || ($isOwner && $shop->isActive()))) {
            abort(404, 'Shop not found.');
        }

        $sort = in_array($request->query('sort'), ['newest', 'price_asc', 'price_desc', 'popular'], true) ? $request->query('sort') : 'newest';
        $listings = $search->paginate(['shop' => $shop->id, 'sort' => $sort, 'include_lapsed_shop' => $isOwner], $viewer);

        $categoryNames = Category::query()
            ->whereIn('slug', $shop->categories ?? [])
            ->pluck('name', 'slug');
        $owner = $shop->user;
        $attrs = $shop->getAttributes();

        return ListingSummaryResource::collection($listings)->additional([
            'isOwner' => (bool) $isOwner,
            // Only the owner learns this: buyers simply can't see a lapsed page.
            'ownerNotice' => $isOwner ? [
                'adsHidden' => $shop->isLapsed(),
                'state' => $shop->subscriptionState(),
                'endsAt' => $shop->subscription_ends_at?->toIso8601String(),
                'services' => $shop->services_status,
            ] : null,
            'shop' => [
                'slug' => $shop->slug,
                'name' => $shop->name,
                'kind' => $shop->kind,
                // Only once the services are checked; the owner sees their review status below.
                'artisan' => $shop->offersServices() ? $shop->artisanDetails() : null,
                // Stars, and where it stands this month in its trade (town, state, Nigeria).
                'ranking' => $rankings->standing($shop),
                // Months and years it finished No. 1 (town, state or Nigeria).
                'awards' => $shop->offersServices() ? Awards::forShop($shop) : [],
                // What customers said about the work (from completed bookings): summary and the latest few.
                'serviceReviews' => $shop->offersServices() ? [
                    'summary' => BookingReviewController::summary($shop),
                    'latest' => ReviewResource::collection(
                        Review::where('shop_id', $shop->id)->with(['reviewer:id,name,avatar_url,avatar_path', 'photos', 'booking:id,trade'])->latest()->limit(3)->get()
                    )->resolve($request),
                ] : null,
                // The owner's verified selfie, once our team approves it (null until then).
                'profilePhotoUrl' => $shop->logo_path ? \App\Support\ImageStore::url($shop->logo_path) : null,
                'description' => $shop->description,
                // A checked lawyer, while their directory listing is paid for (facts only: no reviews or ratings).
                'lawyer' => \App\Support\LawyerPresenter::forShop($shop),
                // Best work, in the owner's order (up to 10 projects).
                'portfolio' => $shop->portfolio()->with('photos')->get()->map(fn ($p) => PortfolioController::present($p))->values(),
                // Ready-made offers at a fixed price (online work only).
                'packages' => $shop->sellsPackages() ? $shop->packages()->where('active', true)->get()->map(fn ($p) => $p->present())->values() : [],
                'categories' => collect($shop->categories ?? [])
                    ->map(fn ($slug) => ['slug' => $slug, 'name' => $categoryNames[$slug] ?? null])
                    ->filter(fn ($c) => $c['name'] !== null)
                    ->values(),
                'photos' => $shop->photos->map(fn ($p) => [
                    'url' => $p->url(),
                    'width' => $p->width,
                    'height' => $p->height,
                    'isCover' => $p->is_cover,
                    'isStorefront' => $p->is_storefront,
                ])->values(),
                'address' => $shop->address,
                'landmark' => $shop->landmark,
                'city' => $shop->city?->name,
                'state' => $shop->state?->name,
                'latitude' => $shop->latitude,
                'longitude' => $shop->longitude,
                'openingHours' => $shop->opening_hours,
                'isCacVerified' => $shop->cac_verified_at !== null,
                'businessSince' => ($shop->approved_at ?? $shop->created_at)?->toIso8601String(),
                'activeListings' => (int) ($attrs['active_listings_count'] ?? 0),
                'owner' => [
                    'id' => $owner->id,
                    'name' => $owner->name,
                    'avatarUrl' => $owner->avatar_url,
                    'isVerified' => $owner->isVerified(),
                    'ratingAvg' => (float) $owner->rating_avg,
                    'ratingCount' => (int) $owner->rating_count,
                ],
            ],
        ])->response();
    }
}
