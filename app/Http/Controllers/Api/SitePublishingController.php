<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Site;
use App\Models\SitePublishPayment;
use App\Services\Payments\PaymentUnavailable;
use App\Services\Payments\SitePublishPayments;
use App\Support\OwnerSite;
use App\Support\PublishingAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Paying to put websites live.
 *   GET  /api/me/site/publishing                     the price, and where each of my websites stands
 *   POST /api/me/site/publish-payments               { site_ids: [...] } start one payment for these websites
 *   POST /api/me/site/publish-payments/{ref}/check   ask Paystack again and put the websites live if it was paid
 */
class SitePublishingController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->overview($request)]);
    }

    public function pay(Request $request, SitePublishPayments $payments): JsonResponse
    {
        $user = $request->user();
        abort_unless(PublishingAccess::charging(), 422, 'Publishing is free right now. There is nothing to pay.');
        abort_if(PublishingAccess::isFree($user), 422, 'Your account publishes for free. There is nothing to pay.');

        $data = $request->validate([
            'site_ids' => ['required', 'array', 'min:1', 'max:'.PublishingAccess::SITE_LIMIT],
            'site_ids.*' => ['required', 'string'],
        ]);

        $ids = array_values(array_unique($data['site_ids']));
        $sites = OwnerSite::sites($request)->whereIn('id', $ids)->get();
        if ($sites->count() !== count($ids)) {
            throw ValidationException::withMessages(['site_ids' => 'One of those websites was not found.']);
        }
        foreach ($sites as $site) {
            if (! $site->name) {
                throw ValidationException::withMessages(['site_ids' => ($site->title ?: 'A website').' needs its address before it can go live.']);
            }
        }

        try {
            $started = $payments->start($user, $ids);
        } catch (PaymentUnavailable $e) {
            report($e);
            abort(503, 'Payment is not available right now. Please try again in a moment.');
        }

        return response()->json(['data' => [
            'reference' => $started['payment']->reference,
            'amount' => $started['payment']->amount,
            'access_code' => $started['access_code'],
            'url' => $started['url'],
            'email' => $user->email,
        ]], 201);
    }

    public function check(Request $request, string $reference, SitePublishPayments $payments): JsonResponse
    {
        $payment = SitePublishPayment::query()->where('reference', $reference)->where('user_id', $request->user()->id)->firstOrFail();
        $payment = $payments->sync($payment);

        return response()->json(['data' => ['status' => $payment->status] + $this->overview($request)]);
    }

    /** @return array<string, mixed> */
    private function overview(Request $request): array
    {
        $user = $request->user();
        $free = PublishingAccess::isFree($user);
        $sites = OwnerSite::sites($request)->get();

        return [
            'price' => PublishingAccess::priceNaira(),
            'months' => PublishingAccess::MONTHS,
            'grace_days' => PublishingAccess::GRACE_DAYS,
            'free' => $free || ! PublishingAccess::charging(),
            'charging' => PublishingAccess::charging(),
            'limit' => PublishingAccess::siteLimit($user),
            'sites' => $sites->map(fn (Site $site) => [
                'id' => $site->id,
                'title' => $site->title,
                'name' => $site->name,
                'state' => PublishingAccess::state($site, $user),
                'paid_until' => $site->paid_until?->toIso8601String(),
                'days_left' => $site->paid_until ? (int) now()->startOfDay()->diffInDays($site->paid_until->copy()->startOfDay(), false) : null,
            ])->all(),
        ];
    }
}
