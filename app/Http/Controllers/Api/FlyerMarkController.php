<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\EventPage;
use App\Services\Payments\FlyerMarkPayments;
use App\Services\Payments\PaymentUnavailable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** The organiser removes "Made with Rezlify" from one event's attending pictures, by paying once. */
class FlyerMarkController extends Controller
{
    /** POST /api/me/events/{id}/remove-mark: starts the payment. */
    public function buy(Request $request, string $id, FlyerMarkPayments $payments): JsonResponse
    {
        $event = $this->mine($request, $id);
        $payments->settle($event);
        if ($event->flyer_clean_at !== null) {
            return response()->json(['data' => ['clean' => true]]);
        }
        if (FlyerMarkPayments::price() <= 0) {
            return response()->json(['message' => 'This is not on sale right now.'], 503);
        }

        try {
            $started = $payments->start($request->user(), $event);
        } catch (PaymentUnavailable $e) {
            report($e);

            return response()->json(['message' => 'We could not reach the payment service. Please try again in a moment.'], 503);
        }

        return response()->json(['data' => [
            'clean' => false,
            'reference' => $started['payment']->reference,
            'url' => $started['url'],
            'access_code' => $started['access_code'],
            'price' => intdiv($started['payment']->amount, 100),
        ]], 201);
    }

    /** POST /api/me/events/{id}/remove-mark/check: confirm it with Paystack. */
    public function check(Request $request, string $id, FlyerMarkPayments $payments): JsonResponse
    {
        $event = $this->mine($request, $id);
        $payments->settle($event);

        return response()->json(['data' => ['clean' => $event->flyer_clean_at !== null]]);
    }

    private function mine(Request $request, string $id): EventPage
    {
        return EventPage::query()->where('user_id', $request->user()->id)->findOrFail($id);
    }
}
