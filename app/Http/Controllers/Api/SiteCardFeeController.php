<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Support\CardFee;
use App\Support\OwnerSite;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** The business chooses who pays Paystack's card charge on online orders. */
class SiteCardFeeController extends Controller
{
    /** GET /api/me/site/card-fee */
    public function show(Request $request): JsonResponse
    {
        return response()->json(['data' => ['payer' => CardFee::payer(OwnerSite::resolve($request))]]);
    }

    /** PUT /api/me/site/card-fee  { payer: business|customer }. Orders already placed keep what they were charged. */
    public function update(Request $request): JsonResponse
    {
        $site = OwnerSite::resolve($request);
        $data = $request->validate(['payer' => ['required', Rule::in([CardFee::BUSINESS, CardFee::CUSTOMER])]]);

        $site->forceFill(['card_fee_payer' => $data['payer']])->save();

        return response()->json(['data' => ['payer' => CardFee::payer($site->fresh())]]);
    }
}
