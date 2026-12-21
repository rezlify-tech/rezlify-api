<?php

namespace App\Http\Controllers\Api;

use App\Enums\ListingStatus;
use App\Enums\UserStatus;
use App\Http\Controllers\Controller;
use App\Enums\ShopStatus;
use App\Models\Listing;
use App\Models\Shop;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;

/**
 * GET /api/sitemap : every live ad and every seller with live ads, for the website's sitemap.xml
 * (so Google can find them). Cached for an hour; only public information.
 */
class SitemapController extends Controller
{
    private const LIMIT = 45_000; // a sitemap file holds 50,000 links

    public function __invoke(): JsonResponse
    {
        $data = Cache::remember('sitemap:v5', now()->addHour(), function () {
            $listings = Listing::query()
                ->where('status', ListingStatus::Active)
                ->whereNotNull('published_at')
                ->visibleToPublic()
                ->latest('updated_at')
                ->limit(self::LIMIT)
                ->get(['id', 'slug', 'updated_at'])
                ->map(fn (Listing $l) => ['id' => $l->id, 'slug' => $l->slug, 'updatedAt' => $l->updated_at?->toIso8601String()]);

            $sellers = User::query()
                ->where('status', UserStatus::Active)
                ->whereHas('listings', fn ($q) => $q->where('status', ListingStatus::Active))
                ->latest('updated_at')
                ->limit(5_000)
                ->get(['id', 'updated_at'])
                ->map(fn (User $u) => ['id' => $u->id, 'updatedAt' => $u->updated_at?->toIso8601String()]);

            $shops = Shop::query()
                ->where('status', ShopStatus::Active)
                ->when(\App\Support\AppSettings::subscriptionsOn(), fn ($q) => $q->where(fn ($q) => $q->whereNull('subscription_ends_at')->orWhere('subscription_ends_at', '>=', now()->subDays(Shop::graceDays()))))
                ->latest('updated_at')
                ->limit(5_000)
                ->get(['slug', 'updated_at'])
                ->map(fn (Shop $s) => ['slug' => $s->slug, 'updatedAt' => $s->updated_at?->toIso8601String()]);

            // Books on sale whose authors share them publicly: each has a buying page.
            $books = \App\Models\SermonBook::query()
                ->whereNotNull('paid_at')
                ->whereNotNull('sale_price')
                ->whereNotNull('share_token')
                ->where('share_on', true)
                ->latest('updated_at')
                ->limit(5_000)
                ->get(['share_token', 'updated_at'])
                ->map(fn ($b) => ['token' => $b->share_token, 'updatedAt' => $b->updated_at?->toIso8601String()]);

            // Every live business website, so search engines find each one's own sitemap.
            $sites = \App\Models\Site::query()
                ->whereNotNull('published')
                ->whereNull('suspended_at')
                ->latest('updated_at')
                ->limit(20_000)
                ->get(['name', 'updated_at'])
                ->map(fn ($s) => ['name' => $s->name, 'updatedAt' => $s->updated_at?->toIso8601String()]);

            return ['listings' => $listings->values()->all(), 'sellers' => $sellers->values()->all(), 'shops' => $shops->values()->all(), 'sites' => $sites->values()->all(), 'books' => $books->values()->all()];
        });

        return response()->json($data);
    }
}
