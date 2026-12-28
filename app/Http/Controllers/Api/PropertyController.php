<?php

namespace App\Http\Controllers\Api;

use App\Enums\ListingStatus;
use App\Http\Controllers\Controller;
use App\Models\Listing;
use App\Services\Listings\ListingCreator;
use App\Services\Payments\PaymentUnavailable;
use App\Services\Payments\PropertyFeePayments;
use App\Support\Property;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PropertyController extends Controller
{
    /** GET /api/property/fee: what posting a property costs (naira; 0 = free). */
    public function fee(): JsonResponse
    {
        return response()->json(['data' => ['price' => Property::postingFee()]]);
    }

    /** POST /api/me/listings/{id}/fee: start paying to publish a property. */
    public function pay(Request $request, PropertyFeePayments $payments, ListingCreator $creator, string $id): JsonResponse
    {
        $listing = $this->own($request, $id);
        abort_if($listing->fee_due === null, 422, 'There is nothing to pay for this ad.');

        try {
            $payments->settle($listing);
            if ($listing->fee_due === null) {
                return response()->json(['data' => ['paid' => true]]);
            }
            // Staff have since made posting free.
            if (Property::postingFee() === 0) {
                $creator->publish($listing);

                return response()->json(['data' => ['paid' => true]]);
            }
            $started = $payments->start($request->user(), $listing);
        } catch (PaymentUnavailable $e) {
            report($e);
            abort(503, "We couldn't start the payment. Please try again shortly.");
        }

        return response()->json(['data' => ['paid' => false, 'url' => $started['url'], 'accessCode' => $started['access_code']]]);
    }

    /** POST /api/me/listings/{id}/fee/check: has the payment arrived? */
    public function check(Request $request, PropertyFeePayments $payments, string $id): JsonResponse
    {
        $listing = $this->own($request, $id);
        if ($listing->fee_due !== null) {
            try {
                $payments->settle($listing);
            } catch (PaymentUnavailable $e) {
                report($e);
            }
        }

        return response()->json(['data' => ['paid' => $listing->fee_due === null]]);
    }

    /** POST /api/me/listings/{id}/still-available: yes, it is. */
    public function stillAvailable(Request $request, string $id): JsonResponse
    {
        $listing = $this->own($request, $id);
        abort_if($listing->asked_at === null || $listing->status === ListingStatus::Sold, 422, 'Nothing to confirm for this ad.');

        // Only an ad we hid for going unanswered comes back by itself.
        $hidden = $listing->status === ListingStatus::Paused && $listing->asked_at->lte(now()->subDays(Property::GRACE_DAYS));
        $listing->forceFill(['confirmed_at' => now(), 'asked_at' => null] + ($hidden ? ['status' => ListingStatus::Active] : []))->save();

        return response()->json(['data' => ['status' => $listing->status->value]]);
    }

    private function own(Request $request, string $id): Listing
    {
        return $request->user()->listings()->whereNot('status', ListingStatus::Removed)->findOrFail($id);
    }
}
