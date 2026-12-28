<?php

namespace App\Http\Controllers\Api;

use App\Enums\ListingStatus;
use App\Http\Controllers\Controller;
use App\Http\Resources\ListingSummaryResource;
use App\Models\City;
use App\Models\State;
use App\Services\Listings\ListingSearch;
use App\Support\AppSettings;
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
            // My ads suggests sponsoring a live ad with fewer views than this (0 = never).
            'remindViews' => $open ? (int) AppSettings::get('sponsor_remind_views') : 0,
            'packages' => $open ? SponsorPackage::query()->where('is_active', true)->orderBy('days')->get()->map->row()->values() : [],
        ]]);
    }

    /**
     * GET /api/sponsored?state=&city=&category=&q=: the sponsored ads this visitor may see.
     * Those sold to their town come first, then their state, then everywhere; turns are shuffled inside each.
     */
    public function shown(Request $request, ListingSearch $search): JsonResponse
    {
        $word = fn (string $key, int $max) => is_string($request->query($key)) ? mb_substr(trim($request->query($key)), 0, $max) : '';
        $state = $word('state', 40) !== '' ? State::query()->where('slug', $word('state', 40))->first() : null;
        $city = $state && $word('city', 80) !== ''
            ? City::query()->where('state_id', $state->id)->whereRaw('LOWER(name) = ?', [mb_strtolower($word('city', 80))])->first()
            : null;
        $filters = array_filter(['category' => $word('category', 60), 'q' => $word('q', 80)], fn ($v) => $v !== '');

        $ads = $search->query($filters, $request->user('sanctum'))
            ->where('boosted_until', '>', now())
            ->where(function ($q) use ($state, $city) {
                $q->whereNull('sponsor_reach')->orWhere('sponsor_reach', 'nation')
                    ->when($state, fn ($q) => $q->orWhere(fn ($q) => $q->where('sponsor_reach', 'state')->where('listings.state_id', $state->id)))
                    ->when($city, fn ($q) => $q->orWhere(fn ($q) => $q->where('sponsor_reach', 'town')->where('listings.city_id', $city->id)));
            })
            ->reorder()
            ->orderByRaw("CASE sponsor_reach WHEN 'town' THEN 0 WHEN 'state' THEN 1 ELSE 2 END")
            ->inRandomOrder()
            ->limit(60)
            ->get();

        return response()->json([
            'data' => ListingSummaryResource::collection($ads)->resolve(),
            'every' => (int) AppSettings::get('sponsor_block_every'),
            'size' => (int) AppSettings::get('sponsor_block_size'),
        ]);
    }

    /** POST /api/me/listings/{id}/sponsor: start paying. */
    public function pay(Request $request, SponsorPayments $payments, string $id): JsonResponse
    {
        $data = $request->validate([
            'package' => ['required', 'integer'],
            'reach' => ['sometimes', 'in:town,state,nation'],
        ], ['package.required' => 'Choose how many days.']);
        abort_unless(SponsorPayments::open(), 422, 'Sponsoring ads is not available right now.');
        $listing = $request->user()->listings()->findOrFail($id);
        abort_unless($listing->status === ListingStatus::Active, 422, 'Only a live ad can be sponsored.');
        $package = SponsorPackage::query()->where('is_active', true)->find($data['package']);
        abort_if($package === null, 422, 'That package is no longer offered. Please choose again.');

        try {
            $started = $payments->start($request->user(), $listing, $package, $data['reach'] ?? 'nation');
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
