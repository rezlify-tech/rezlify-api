<?php

namespace App\Http\Controllers\Api;

use App\Enums\ListingStatus;
use App\Http\Controllers\Controller;
use App\Http\Resources\ListingSummaryResource;
use App\Models\Listing;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Saved items (the heart). Saving twice or removing twice is harmless,
 * so a double tap or a retry never breaks anything.
 */
class SavedController extends Controller
{
    private const MAX_SAVED = 500;

    /** GET /api/me/saved?page= : your saved items, newest saved first (sold ones stay, marked unavailable) */
    public function index(Request $request): JsonResponse
    {
        $me = $request->user();

        $listings = Listing::query()
            ->join('favorites', 'favorites.listing_id', '=', 'listings.id')
            ->where('favorites.user_id', $me->id)
            ->whereIn('listings.status', [ListingStatus::Active, ListingStatus::Sold, ListingStatus::Paused])
            ->select('listings.*', 'favorites.created_at as saved_at')
            ->with(Listing::SUMMARY_RELATIONS)
            ->withCount('photos')
            ->orderByDesc('favorites.created_at')
            ->paginate(24);

        $data = $listings->getCollection()->map(function (Listing $listing) use ($request) {
            $listing->setAttribute('is_saved', true);

            return (new ListingSummaryResource($listing))->resolve($request) + [
                'available' => $listing->status === ListingStatus::Active,
                'savedAt' => $listing->saved_at ? \Illuminate\Support\Carbon::parse($listing->saved_at)->toIso8601String() : null,
            ];
        });

        return response()->json([
            'data' => $data,
            'meta' => ['current_page' => $listings->currentPage(), 'last_page' => $listings->lastPage(), 'total' => $listings->total()],
        ]);
    }

    /** GET /api/me/saved/ids : every id you've saved, so hearts show right on any page */
    public function ids(Request $request): JsonResponse
    {
        $ids = DB::table('favorites')
            ->where('user_id', $request->user()->id)
            ->orderByDesc('created_at')
            ->limit(self::MAX_SAVED)
            ->pluck('listing_id');

        return response()->json(['data' => $ids]);
    }

    /** POST /api/listings/{id}/save */
    public function store(Request $request, string $id): JsonResponse
    {
        $me = $request->user();
        $listing = Listing::query()->whereKey($id)->where('status', ListingStatus::Active)->first();
        abort_unless($listing, 404, 'This item is no longer available.');

        DB::transaction(function () use ($me, $listing) {
            $count = DB::table('favorites')->where('user_id', $me->id)->count();
            if ($count >= self::MAX_SAVED) {
                abort(422, 'You can save up to '.self::MAX_SAVED.' items. Remove some to save more.');
            }

            $added = DB::table('favorites')->insertOrIgnore([
                'user_id' => $me->id,
                'listing_id' => $listing->id,
                'created_at' => now(),
            ]);
            if ($added) {
                Listing::whereKey($listing->id)->increment('favorites_count');
            }
        });

        return response()->json(['saved' => true]);
    }

    /** DELETE /api/listings/{id}/save */
    public function destroy(Request $request, string $id): JsonResponse
    {
        $removed = DB::table('favorites')->where('user_id', $request->user()->id)->where('listing_id', $id)->delete();
        if ($removed) {
            Listing::whereKey($id)->where('favorites_count', '>', 0)->decrement('favorites_count');
        }

        return response()->json(['saved' => false]);
    }
}
