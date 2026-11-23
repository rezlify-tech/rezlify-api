<?php

namespace App\Http\Controllers\Api\Admin;

use App\Enums\ListingStatus;
use App\Enums\OrderStatus;
use App\Enums\ReportStatus;
use App\Enums\ShopStatus;
use App\Http\Controllers\Controller;
use App\Models\ArtisanAward;
use App\Models\Booking;
use App\Models\City;
use App\Models\IdentityVerification;
use App\Models\Listing;
use App\Models\Order;
use App\Models\Report;
use App\Models\Shop;
use App\Models\ShopChange;
use App\Models\ShopRenewal;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * GET /api/admin/overview: what's waiting for this staff member, only in the areas their role
 * allows. The admin app's home page and menu badges.
 */
class OverviewController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $me = $request->user();
        $waiting = [];

        $areas = [
            'ads.review' => fn () => ['ads' => Listing::where('status', ListingStatus::PendingReview)->count()],
            'reports.handle' => fn () => ['reports' => Report::whereIn('status', [ReportStatus::Open, ReportStatus::Reviewing])->count()],
            'businesses.review' => fn () => [
                'businesses' => Shop::where('status', ShopStatus::Pending)->count()
                    + Shop::where('status', ShopStatus::Active)->where('services_status', Shop::SERVICES_PENDING)->count()
                    + ShopChange::where('status', 'pending')->count(),
                'lawyers' => \App\Models\LawyerProfile::where('status', \App\Models\LawyerProfile::PENDING)->count(),
                'webpages' => \App\Models\Site::where('review_status', \App\Models\Site::REVIEW_PENDING)->count(),
                'requests' => \App\Models\SiteRequest::where('status', 'new')->count(),
            ],
            'verifications.review' => fn () => ['verifications' => IdentityVerification::where('status', 'pending')->count()],
            'orders.disputes' => fn () => ['orders' => Order::where('status', OrderStatus::Disputed)->count()],
            'bookings.disputes' => fn () => ['bookings' => Booking::where('status', Booking::DISPUTED)->count()],
            'money.confirm' => fn () => [
                'payments' => ShopRenewal::where('status', ShopRenewal::REQUESTED)->count()
                    + \App\Models\LawyerPayment::where('status', \App\Models\LawyerPayment::REQUESTED)->count(),
                    + \App\Models\SitePayment::where('status', \App\Models\SitePayment::REQUESTED)->count(),
            ],
            'awards.gifts' => fn () => ['gifts' => ArtisanAward::where('gift_status', ArtisanAward::WAITING)->count()],
            'towns.manage' => fn () => ['towns' => City::where('status', City::PENDING)->count()],
        ];
        foreach ($areas as $permission => $count) {
            if ($me->hasPermission($permission)) {
                $waiting += $count();
            }
        }

        return response()->json([
            'data' => [
                'waiting' => $waiting,
                'role' => $me->staffRole?->name,
                'permissions' => $me->staffRole?->granted() ?? [],
            ],
        ]);
    }
}
