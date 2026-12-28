<?php

namespace App\Http\Controllers\Api;

use App\Enums\ListingStatus;
use App\Http\Controllers\Controller;
use App\Models\SponsorPackage;
use App\Models\SponsorPayment;
use App\Services\Payments\PaymentUnavailable;
use App\Services\Payments\SponsorPayments;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SponsorController extends Controller
{
    /** GET /api/sponsor/packages: what sponsoring costs (naira). */
    public function packages(): JsonResponse
    {
        $open = SponsorPayments::open();

        return response()->json(['data' => [
            'open' => $open,
            'packages' => $open ? SponsorPackage::query()->where('is_active', true)->orderBy('days')->get()->map->row()->values() : [],
        ]]);
    }

    /** POST /api/me/listings/{id}/sponsor: start paying. */
    public function pay(Request $request, SponsorPayments $payments, string $id): JsonResponse
    {
        $data = $request->validate(['package' => ['required', 'integer']], ['package.required' => 'Choose how many days.']);
        abort_unless(SponsorPayments::open(), 422, 'Sponsoring ads is not available right now.');
        $listing = $request->user()->listings()->findOrFail($id);
        abort_unless($listing->status === ListingStatus::Active, 422, 'Only a live ad can be sponsored.');
        $package = SponsorPackage::query()->where('is_active', true)->find($data['package']);
        abort_if($package === null, 422, 'That package is no longer offered. Please choose again.');

        try {
            $started = $payments->start($request->user(), $listing, $package);
        } catch (PaymentUnavailable $e) {
            report($e);
            abort(503, "We couldn't start the payment. Please try again shortly.");
        }

        return response()->json(['data' => ['url' => $started['url'], 'accessCode' => $started['access_code'], 'reference' => $started['payment']->reference]]);
    }

    /** POST /api/me/sponsor/{reference}/check: has the payment arrived? */
    public function check(Request $request, SponsorPayments $payments, string $reference): JsonResponse
    {
        $payment = SponsorPayment::query()->where('user_id', $request->user()->id)->where('reference', $reference)->firstOrFail();
        try {
            $payments->sync($payment);
        } catch (PaymentUnavailable $e) {
            report($e);
        }

        return response()->json(['data' => ['paid' => $payment->refresh()->status === SponsorPayment::PAID]]);
    }
}
