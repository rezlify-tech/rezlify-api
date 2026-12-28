<?php

namespace App\Http\Controllers\Api;

use App\Enums\ListingStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Listings\StoreListingRequest;
use App\Http\Resources\ListingDetailResource;
use App\Http\Resources\ListingSummaryResource;
use App\Http\Resources\MyListingResource;
use App\Models\Listing;
use App\Services\Listings\HomeFeed;
use App\Services\Listings\ListingCreator;
use App\Services\Listings\ListingSearch;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Cache;

class ListingController extends Controller
{
    /** GET /api/listings: search and filter live ads. */
    public function index(Request $request, ListingSearch $search): AnonymousResourceCollection
    {
        $filters = $request->only(['q', 'seller', 'category', 'brand', 'min_price', 'max_price', 'condition', 'state', 'verified', 'buy_now', 'f', 'sort', 'fit_make', 'fit_model', 'fit_year', 'max_total']);

        return ListingSummaryResource::collection($search->paginate($filters, $request->user('sanctum')));
    }

    /** The homepage shelves, in the order they appear. Each is a normal search. */
    private const SHELVES = [
        'hot' => ['sort' => 'hot'],
        'popular' => ['sort' => 'popular'],
        'new' => ['sort' => 'newest'],
        'protected' => ['buy_now' => '1'],
        'bargains' => ['max_price' => '50000', 'sort' => 'newest'],
        'verified' => ['verified' => '1'],
    ];

    /**
     * GET /api/listings/shelves: every homepage shelf in one request (up to 10 ads each).
     * Cached for a minute: the same for everyone, and cheap to serve to lots of visitors.
     */
    public function shelves(ListingSearch $search): JsonResponse
    {
        $data = Cache::remember('listings:shelves', now()->addMinute(), function () use ($search) {
            $out = [];
            foreach (self::SHELVES as $key => $filters) {
                $out[$key] = ListingSummaryResource::collection($search->query($filters)->limit(10)->get())->resolve();
            }

            return $out;
        });

        return response()->json(['data' => $data]);
    }

    /**
     * GET /api/listings/feed?terms[]=iphone&categories[]=phones
     * The homepage list: up to 30 ads picked from the visitor's interests, then the newest ads (50 in all).
     */
    public function feed(Request $request, HomeFeed $feed): JsonResponse
    {
        $clean = fn (string $key, int $max) => collect((array) $request->query($key, []))
            ->filter(fn ($v) => is_string($v))
            ->map(fn (string $v) => mb_substr(trim(preg_replace('/\s+/', ' ', $v)), 0, $max))
            ->filter(fn (string $v) => mb_strlen($v) >= 2)
            ->unique()
            ->take(5)
            ->values()
            ->all();

        $terms = $clean('terms', 60);
        $categories = array_values(array_filter($clean('categories', 60), fn ($s) => preg_match('/^[a-z0-9-]+$/', $s)));

        ['forYou' => $forYou, 'fresh' => $fresh] = $feed->build($terms, $categories, $request->user('sanctum'));

        return response()->json([
            'forYou' => ListingSummaryResource::collection($forYou)->resolve(),
            'fresh' => ListingSummaryResource::collection($fresh)->resolve(),
        ]);
    }

    /** GET /api/listings/{id}: the item page, plus similar ads. */
    public function show(Request $request, string $id): JsonResponse
    {
        $viewer = $request->user('sanctum');

        $listing = Listing::query()
            ->with(Listing::DETAIL_RELATIONS)
            ->withCount('photos')
            ->when($viewer, fn ($q) => $q->withExists(['favoritedBy as is_saved' => fn ($f) => $f->where('users.id', $viewer->id)]))
            ->findOrFail($id);

        $isOwner = $viewer && $viewer->id === $listing->user_id;
        $isStaff = (bool) $viewer?->isStaff();

        // Only live ads are public. Owners can preview their own pending or paused ads,
        // and moderators can open any ad (to check it before approving).
        if (! $listing->isActive() && ! $isOwner && ! $isStaff && $listing->status !== ListingStatus::Sold) {
            abort(404);
        }
        // A business that didn't renew: its ads are hidden from everyone but the owner and staff.
        if ($listing->shop?->isLapsed() && ! $isOwner && ! $isStaff) {
            abort(404);
        }

        $listing->user->loadCount(['listings as active_listings_count' => fn ($q) => $q->where('status', ListingStatus::Active)]);

        // Count one view per visitor per ad per hour; owners and moderators don't count.
        if (! $isOwner && ! $isStaff) {
            $key = 'viewed:'.$listing->id.':'.($viewer?->id ?? $request->ip());
            if (Cache::add($key, true, now()->addHour())) {
                $listing->increment('views_count');
            }
        }

        $similar = Listing::query()
            ->where('status', ListingStatus::Active)
            ->whereNotNull('published_at')
            ->where('category_id', $listing->category_id)
            ->whereKeyNot($listing->id)
            ->visibleToPublic()
            ->with(Listing::SUMMARY_RELATIONS)
            ->withCount('photos')
            ->orderByRaw('CASE WHEN state_id = ? THEN 0 ELSE 1 END', [$listing->state_id])
            ->latest('published_at')
            ->limit(8)
            ->get();

        return response()->json([
            'data' => new ListingDetailResource($listing),
            'similar' => ListingSummaryResource::collection($similar),
            'isOwner' => $isOwner,
            // A moderator looking at an ad the public can't see yet.
            'isStaffPreview' => $isStaff && ! $isOwner && ! $listing->isActive() && $listing->status !== ListingStatus::Sold,
        ]);
    }

    /** POST /api/listings: post an ad with photos. */
    public function store(StoreListingRequest $request, ListingCreator $creator): JsonResponse
    {
        $user = $request->user();

        if (! $user->isActive()) {
            abort(403, 'Your account cannot post ads right now. Please contact support.');
        }

        $listing = $creator->create(
            $user,
            array_merge($request->validated(), ['specs' => $request->input('specs', [])]),
            $request->categoryModel(),
            $request->stateModel(),
            $request->cityModel(),
            $request->file('photos', []),
        );

        $listing->load(Listing::SUMMARY_RELATIONS)->loadCount('photos');

        return (new MyListingResource($listing))
            ->additional(['message' => $listing->isActive()
                ? 'Your ad is live.'
                : 'Your ad has been sent for review. It will go live shortly.'])
            ->response()
            ->setStatusCode(201);
    }
}
