<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Site;
use App\Services\Payments\Paystack;
use App\Support\CardFee;
use App\Support\OwnerSite;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** How a business takes online payments: whether it does, and who pays Paystack's card charge. */
class SiteCardFeeController extends Controller
{
    /** GET /api/me/site/card-fee */
    public function show(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->payload(OwnerSite::resolve($request))]);
    }

    /**
     * PUT /api/me/site/card-fee  { payer?: business|customer, online?: bool }
     * Orders already placed keep what they were charged.
     */
    public function update(Request $request): JsonResponse
    {
        $site = OwnerSite::resolve($request);
        $data = $request->validate([
            'payer' => ['sometimes', Rule::in([CardFee::BUSINESS, CardFee::CUSTOMER])],
            'online' => ['sometimes', 'boolean'],
        ]);

        $site->forceFill(array_filter([
            'card_fee_payer' => $data['payer'] ?? null,
            'online_payments' => array_key_exists('online', $data) ? (bool) $data['online'] : null,
        ], fn ($v) => $v !== null))->save();

        return response()->json(['data' => $this->payload($site->fresh())]);
    }

    private function payload(Site $site): array
    {
        return [
            'payer' => CardFee::payer($site),
            'online' => $site->getAttribute('online_payments') !== false,
            // Without a verified bank account there is nowhere to pay the money, so customers are not asked to pay online.
            'has_account' => $site->user?->defaultPayoutAccount !== null,
            'live' => Paystack::siteCanTakePayments($site),
        ];
    }
}
