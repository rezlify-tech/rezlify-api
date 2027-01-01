<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AiTopUp;
use App\Services\Payments\AiTopUpPayments;
use App\Services\Payments\PaymentUnavailable;
use App\Support\AiAllowance;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Buying extra AI tries after the free ones for the day are used. */
class AiTopUpController extends Controller
{
    /** POST /api/me/ai-top-ups { feature }: starts the payment. */
    public function buy(Request $request, AiTopUpPayments $payments): JsonResponse
    {
        $data = $request->validate(['feature' => ['required', 'string', Rule::in(array_keys(AiAllowance::FEATURES))]]);

        if (! AiAllowance::onSale($data['feature'])) {
            return response()->json(['message' => 'Extra tries are not on sale right now. Please come back tomorrow.'], 503);
        }

        try {
            $started = $payments->start($request->user(), $data['feature']);
        } catch (PaymentUnavailable $e) {
            report($e);

            return response()->json(['message' => 'We could not reach the payment service. Please try again in a moment.'], 503);
        }

        $topUp = $started['topUp'];

        return response()->json(['data' => [
            'reference' => $topUp->reference,
            'url' => $started['url'],
            'access_code' => $started['access_code'],
            'uses' => $topUp->uses,
            'price' => intdiv($topUp->amount, 100),
        ]], 201);
    }

    /** POST /api/me/rezai/top-ups: the same, for Rezlify AI. Kept apart so that builds are bought by whoever makes them. */
    public function rezai(Request $request, AiTopUpPayments $payments): JsonResponse
    {
        $request->merge(['feature' => 'rezai']);

        return $this->buy($request, $payments);
    }

    /** POST /api/me/ai-top-ups/{reference}/check: confirm it with Paystack. */
    public function check(Request $request, string $reference, AiTopUpPayments $payments): JsonResponse
    {
        $topUp = AiTopUp::where('user_id', $request->user()->id)->where('reference', $reference)->firstOrFail();
        $topUp = $payments->sync($topUp);

        return response()->json(['data' => [
            'status' => $topUp->status,
            'paid' => $topUp->status === AiTopUp::PAID,
            'left' => AiAllowance::left($request->user()->id, $topUp->feature),
        ]]);
    }
}
