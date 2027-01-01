<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AiTopUp;
use App\Models\RezaiPlan;
use App\Services\Rezai\Credits;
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
        $data = $request->validate(['feature' => ['required', 'string', Rule::in(array_diff(array_keys(AiAllowance::FEATURES), ['rezai']))]]);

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

    /** POST /api/me/rezai/top-ups { item: small|medium|large|plan }: Rezlify AI credits. */
    public function rezai(Request $request, AiTopUpPayments $payments): JsonResponse
    {
        $item = $request->validate(['item' => ['required', 'string', 'in:small,medium,large,plan']])['item'];
        $offer = Credits::offer();
        $chosen = $item === 'plan' ? ($offer['plan'] ?? null) : collect($offer['packs'] ?? [])->firstWhere('id', $item);
        if (! $chosen) {
            return response()->json(['message' => 'That is not on sale right now.'], 503);
        }
        if ($item === 'plan' && RezaiPlan::query()->where('user_id', $request->user()->id)->where('renews', true)->exists()) {
            return response()->json(['message' => 'You are already on the monthly plan. It renews by itself.'], 422);
        }

        try {
            $started = $payments->startCredits($request->user(), $item === 'plan' ? 'plan' : 'pack', $chosen['price'], $chosen['credits']);
        } catch (PaymentUnavailable $e) {
            report($e);

            return response()->json(['message' => 'We could not reach the payment service. Please try again in a moment.'], 503);
        }

        return response()->json(['data' => [
            'reference' => $started['topUp']->reference,
            'url' => $started['url'],
            'access_code' => $started['access_code'],
        ]], 201);
    }

    /** POST /api/me/rezai/plan/cancel: no more charges. Credits already paid for stay. */
    public function cancelPlan(Request $request): JsonResponse
    {
        $plan = RezaiPlan::query()->where('user_id', $request->user()->id)->firstOrFail();
        $plan->forceFill(['renews' => false, 'cancelled_at' => now(), 'authorization' => null])->save();

        return response()->json(['data' => $plan->present()]);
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
