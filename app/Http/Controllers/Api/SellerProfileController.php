<?php

namespace App\Http\Controllers\Api;

use App\Enums\ListingStatus;
use App\Enums\OrderStatus;
use App\Http\Controllers\Controller;
use App\Http\Resources\ListingSummaryResource;
use App\Models\User;
use App\Services\Listings\ListingSearch;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * A seller's public page: who they are, how trusted they are, and their live ads.
 * Never shows email, phone or exact address.
 */
class SellerProfileController extends Controller
{
    /** GET /api/users/{id}?sort= (public) */
    public function show(Request $request, ListingSearch $search, string $id): JsonResponse
    {
        $seller = User::query()
            ->with(['city', 'state', 'shop'])
            ->withCount([
                'listings as active_listings_count' => fn ($q) => $q->where('status', ListingStatus::Active),
                'sales as completed_sales_count' => fn ($q) => $q->where('status', OrderStatus::Released),
            ])
            ->find($id);

        if (! $seller || ! $seller->isActive()) {
            abort(404, 'Seller not found.');
        }

        $sort = in_array($request->query('sort'), ['newest', 'price_asc', 'price_desc', 'popular'], true) ? $request->query('sort') : 'newest';
        $listings = $search->paginate(['seller' => $seller->id, 'sort' => $sort], $request->user('sanctum'));

        $attrs = $seller->getAttributes();

        return ListingSummaryResource::collection($listings)->additional([
            'seller' => [
                'id' => $seller->id,
                'name' => $seller->name,
                'avatarUrl' => $seller->avatar_url,
                'bio' => $seller->bio,
                'isVerified' => $seller->isVerified(),
                'verifiedAt' => $seller->verified_at?->toIso8601String(),
                'memberSince' => $seller->created_at?->toIso8601String(),
                'city' => $seller->city?->name,
                'state' => $seller->state?->name,
                'ratingAvg' => (float) $seller->rating_avg,
                'ratingCount' => (int) $seller->rating_count,
                'activeListings' => (int) ($attrs['active_listings_count'] ?? 0),
                'completedSales' => (int) ($attrs['completed_sales_count'] ?? 0),
                'lastActive' => $this->lastActive($seller->last_seen_at),
                'shopSlug' => $seller->shop?->isActive() ? $seller->shop->slug : null,
            ],
        ])->response();
    }

    /** A rough "last active" so buyers know if they'll get a reply, without tracking people too closely. */
    private function lastActive($seenAt): ?string
    {
        if (! $seenAt) {
            return null;
        }

        return match (true) {
            $seenAt->gt(now()->subMinutes(10)) => 'online',
            $seenAt->isToday() => 'today',
            $seenAt->gt(now()->subDays(7)) => 'this_week',
            default => 'a_while_ago',
        };
    }
}
