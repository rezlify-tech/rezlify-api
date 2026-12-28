<?php

namespace App\Http\Controllers\Api;

use App\Enums\ListingStatus;
use App\Enums\OrderStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Listings\UpdateListingRequest;
use App\Http\Resources\MyListingResource;
use App\Models\Listing;
use App\Models\Order;
use App\Support\Property;
use App\Services\Listings\ListingCreator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Validation\Rule;

/**
 * The seller's own ads ("My ads").
 */
class MyListingController extends Controller
{
    /** Tabs on My ads, and which statuses each one shows. */
    private const TABS = [
        'active' => [ListingStatus::Active],
        'pending' => [ListingStatus::PendingReview, ListingStatus::Rejected, ListingStatus::Draft],
        'paused' => [ListingStatus::Paused],
        'sold' => [ListingStatus::Sold],
    ];

    /** GET /api/me/listings?tab=all|active|pending|paused|sold */
    public function index(Request $request): AnonymousResourceCollection
    {
        $user = $request->user();
        $tab = $request->query('tab', 'all');

        $listings = $user->listings()
            ->with(Listing::SUMMARY_RELATIONS)
            ->withCount('photos')
            ->when(isset(self::TABS[$tab]), fn ($q) => $q->whereIn('status', self::TABS[$tab]))
            ->whereNot('status', ListingStatus::Removed)
            ->latest()
            ->paginate(30)
            ->withQueryString();

        $byStatus = $user->listings()
            ->toBase()
            ->selectRaw('status, count(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status');

        $counts = ['all' => 0];
        foreach (self::TABS as $name => $statuses) {
            $counts[$name] = collect($statuses)->sum(fn ($s) => (int) ($byStatus[$s->value] ?? 0));
            $counts['all'] += $counts[$name];
        }

        return MyListingResource::collection($listings)->additional(['counts' => $counts]);
    }

    /** PATCH /api/me/listings/{id}  { "status": "sold" | "paused" | "active" } */
    public function update(Request $request, string $id): MyListingResource
    {
        $listing = $this->ownListing($request, $id);

        $data = $request->validate([
            'status' => ['required', Rule::in(['sold', 'paused', 'active'])],
            // Asked when marking sold: where did it sell?
            'sold_via' => ['nullable', Rule::in(['rezlify', 'elsewhere'])],
        ]);

        $allowed = match ($data['status']) {
            'sold', 'paused' => in_array($listing->status, [ListingStatus::Active, ListingStatus::Paused], true),
            'active' => in_array($listing->status, [ListingStatus::Paused, ListingStatus::Sold], true),
        };

        if ($data['status'] === 'sold' && $listing->site_product_id) {
            abort(422, 'This ad comes from your Products. Change the stock there (Studio → Products).');
        }

        if (! $allowed) {
            abort(422, "This ad can't be changed to {$data['status']} right now.");
        }

        if ($data['status'] === 'active' && $listing->status === ListingStatus::Sold && Property::is($listing) && Property::postingFee() > 0) {
            abort(422, 'This property was marked as taken. Post it as a new property.');
        }
        // Back on the market: the "still available?" clock starts again.
        if ($data['status'] === 'active' && $listing->confirmed_at !== null) {
            $listing->forceFill(['confirmed_at' => now(), 'asked_at' => null]);
        }

        match ($data['status']) {
            'sold' => $listing->markSold($data['sold_via'] ?? null),
            'paused' => $listing->forceFill(['status' => ListingStatus::Paused])->save(),
            // Reposting: back to live (it was approved before), with a fresh date.
            'active' => $listing->forceFill([
                'status' => ListingStatus::Active,
                'sold_at' => null,
                'sold_via' => null,
                'published_at' => $listing->published_at ? now() : null,
            ])->save(),
        };

        return new MyListingResource($listing->load(Listing::SUMMARY_RELATIONS)->loadCount('photos'));
    }

    /** GET /api/me/listings/{id}: everything the edit form needs. */
    public function show(Request $request, string $id): JsonResponse
    {
        $listing = $this->ownListing($request, $id);
        $listing->load(['category.parent', 'state', 'city', 'photos']);

        return response()->json([
            'data' => [
                'id' => $listing->id,
                'slug' => $listing->slug,
                'status' => $listing->status->value,
                'rejectionReason' => $listing->rejection_reason,
                'category' => [
                    'slug' => $listing->category->slug,
                    'name' => $listing->category->name,
                    'parentSlug' => $listing->category->parent?->slug,
                ],
                'title' => $listing->title,
                'description' => $listing->description,
                'condition' => $listing->condition->value,
                'price' => intdiv($listing->price, 100), // naira, like the form
                'negotiable' => (bool) $listing->is_negotiable,
                'quantity' => (int) $listing->quantity,
                'state' => $listing->state?->slug,
                'city' => $listing->city?->name,
                'delivery' => $listing->delivery_options ?? ['meetup'],
                'specs' => (object) ($listing->specs ?? []),
                'contactPhone' => $listing->contact_phone,
                'fits' => $listing->fits()->get()->map(fn ($f) => ['make' => $f->make, 'model' => $f->model, 'from' => $f->year_from, 'to' => $f->year_to])->values(),
                'photos' => $listing->photos->map(fn ($p) => ['id' => $p->id, 'url' => $p->url])->values(),
                // Why it can't be edited right now, if it can't.
                'locked' => $this->lockReason($listing),
            ],
        ]);
    }

    /** POST /api/me/listings/{id} (multipart): save changes to an ad. */
    public function edit(UpdateListingRequest $request, ListingCreator $creator, string $id): MyListingResource
    {
        $listing = $this->ownListing($request, $id);

        if ($reason = $this->lockReason($listing)) {
            abort(422, $reason);
        }

        $creator->update(
            $listing,
            $request->validated(),
            $request->categoryModel(),
            $request->stateModel(),
            $request->cityModel(),
            $request->input('order', []),
            $request->file('photos', []),
        );

        return new MyListingResource($listing->fresh()->load(Listing::SUMMARY_RELATIONS)->loadCount('photos'));
    }

    /** Ads can't be edited once sold, or while someone is buying them. */
    private function lockReason(Listing $listing): ?string
    {
        if ($listing->site_product_id) {
            return 'This ad comes from your Products. Edit the product in Studio → Products and the ad changes with it.';
        }

        if ($listing->status === ListingStatus::Sold) {
            return 'This ad is marked as sold. Repost it first if you want to change it.';
        }

        $busy = Order::query()
            ->where('listing_id', $listing->id)
            ->whereIn('status', [OrderStatus::PendingPayment, OrderStatus::Paid, OrderStatus::HandedOver, OrderStatus::Disputed])
            ->exists();

        return $busy ? 'Someone is buying this item right now, so it can\'t be changed until that order is finished.' : null;
    }

    /** DELETE /api/me/listings/{id} */
    public function destroy(Request $request, string $id): JsonResponse
    {
        $listing = $this->ownListing($request, $id);

        // Soft delete: kept for order history and reports, hidden everywhere else.
        $listing->delete();

        return response()->json(['message' => 'Ad deleted.']);
    }

    private function ownListing(Request $request, string $id): Listing
    {
        return $request->user()->listings()->whereNot('status', ListingStatus::Removed)->findOrFail($id);
    }
}
