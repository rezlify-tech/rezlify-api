<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Shop;
use App\Models\Site;
use App\Models\SiteOrder;
use App\Models\SiteOrderPayout;
use App\Services\Payments\SiteOrderRefunds;
use App\Support\AppSettings;
use App\Support\Emails;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * The owner's website orders.
 *
 *   GET   /api/me/site/orders?status=new|confirmed|completed|cancelled
 *   GET   /api/me/site/orders/{id}
 *   GET   /api/me/site/earnings      what is waiting, what is on its way, what has been paid out
 *   PATCH /api/me/site/orders/{id}   { status }    new → confirmed → completed, or cancelled (puts the stock back)
 */
class SiteOrderController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $site = $this->mySite($request);
        $request->validate(['status' => ['sometimes', Rule::in(array_keys(SiteOrder::NEXT))]]);

        $orders = $site->orders()->visibleToOwner()->with('items')
            ->when($request->query('status'), fn ($query, $status) => $query->where('status', $status))
            ->paginate(20);

        return response()->json([
            'data' => $orders->getCollection()->map(fn (SiteOrder $order) => $order->present(owner: true))->values(),
            'meta' => ['page' => $orders->currentPage(), 'last_page' => $orders->lastPage(), 'total' => $orders->total()],
            'counts' => $site->orders()->visibleToOwner()->reorder()->selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status'),
        ]);
    }

    /** Money from orders customers paid online. Kobo. */
    public function earnings(Request $request): JsonResponse
    {
        $site = $this->mySite($request);
        $paid = fn () => $site->orders()->where('payment_status', SiteOrder::PAID)->reorder();
        $payouts = SiteOrderPayout::query()->whereHas('order', fn ($q) => $q->where('site_id', $site->id));
        $user = $request->user();

        return response()->json(['data' => [
            // Paid by the customer; the order is not done yet.
            'waiting' => (int) $paid()->whereIn('status', [SiteOrder::NEW, SiteOrder::CONFIRMED])->sum('owner_amount'),
            // Done; Rezlify pays it after the waiting time (or as soon as a bank account is added).
            'on_its_way' => (int) $paid()->where('status', SiteOrder::COMPLETED)->whereDoesntHave('payout', fn ($q) => $q->where('status', SiteOrderPayout::SUCCESSFUL))->sum('owner_amount'),
            'paid_out' => (int) (clone $payouts)->where('status', SiteOrderPayout::SUCCESSFUL)->sum('amount'),
            'has_bank_account' => $user->defaultPayoutAccount()->exists(),
            'refunds_due' => $site->orders()->where('payment_status', SiteOrder::REFUND_DUE)->reorder()->count(),
            'release_hours' => (int) AppSettings::get('site_order_release_hours'),
            'recent' => (clone $payouts)->with('order:id,code')->latest()->limit(10)->get()->map(fn (SiteOrderPayout $p) => [
                'code' => $p->order?->code,
                'amount' => $p->amount,
                'status' => $p->status,
                'sent_at' => $p->sent_at?->toIso8601String(),
            ])->values(),
        ]]);
    }

    public function show(Request $request, string $id): JsonResponse
    {
        $order = $this->mySite($request)->orders()->visibleToOwner()->with('items')->whereKey($id)->firstOrFail();

        return response()->json(['data' => $order->present(owner: true)]);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $order = $this->mySite($request)->orders()->visibleToOwner()->with('items')->whereKey($id)->firstOrFail();
        $data = $request->validate([
            'status' => ['sometimes', Rule::in(array_keys(SiteOrder::NEXT))],
            'dispatch' => ['sometimes', 'boolean'],
            'rider_name' => ['nullable', 'string', 'max:80'],
            'rider_phone' => ['nullable', 'string', 'max:20'],
        ]);

        if (! empty($data['dispatch'])) {
            return $this->sendOut($order, $data);
        }
        if (! isset($data['status'])) {
            throw ValidationException::withMessages(['status' => 'Choose what to do with this order.']);
        }

        try {
            $order->moveTo($data['status']);
        } catch (DomainException $e) {
            throw ValidationException::withMessages(['status' => $e->getMessage()]);
        }

        // Cancelling an order the customer paid for sends their money back.
        if ($order->fresh()->payment_status === SiteOrder::REFUND_DUE) {
            app(SiteOrderRefunds::class)->refund($order->fresh());
        }
        Emails::siteOrderStatus($order->fresh());

        return response()->json(['data' => $order->fresh('items')->present(owner: true)]);
    }

    /** Marks a confirmed delivery order as out for delivery, with the rider if the owner gives one. */
    private function sendOut(SiteOrder $order, array $data): JsonResponse
    {
        $phone = null;
        if (filled($data['rider_phone'] ?? null)) {
            $phone = \App\Support\Phone::normalize($data['rider_phone']);
            if (! $phone) {
                throw ValidationException::withMessages(['rider_phone' => 'Enter a Nigerian mobile number for the rider, like 0803 123 4567.']);
            }
        }

        try {
            $first = $order->dispatch($data['rider_name'] ?? null, $phone);
        } catch (DomainException $e) {
            throw ValidationException::withMessages(['status' => $e->getMessage()]);
        }

        if ($first) {
            Emails::siteOrderDispatched($order->fresh());
        }

        return response()->json(['data' => $order->fresh('items')->present(owner: true)]);
    }

    /** GET /api/me/site/delivery : the delivery rules, as the owner set them. */
    public function delivery(Request $request): JsonResponse
    {
        return response()->json(['data' => \App\Support\SiteDelivery::for($this->mySite($request))]);
    }

    /**
     * PUT /api/me/site/delivery : { enabled, flat_fee, areas: [{ name, fee }], fee_pay: online|rider, eta }
     * Fees are kobo. The new rules apply to orders placed from now on; orders already placed keep their fee.
     */
    public function updateDelivery(Request $request): JsonResponse
    {
        $site = $this->mySite($request);
        $max = \App\Support\SiteDelivery::MAX_FEE;
        $data = $request->validate([
            'enabled' => ['required', 'boolean'],
            'flat_fee' => ['nullable', 'integer', 'min:0', "max:{$max}"],
            'areas' => ['nullable', 'array', 'max:'.\App\Support\SiteDelivery::MAX_AREAS],
            'areas.*.name' => ['required', 'string', 'max:60'],
            'areas.*.fee' => ['required', 'integer', 'min:0', "max:{$max}"],
            'fee_pay' => ['required', Rule::in(['online', 'rider'])],
            'eta' => ['nullable', 'string', 'max:80'],
        ]);

        $areas = collect($data['areas'] ?? [])->map(fn ($a) => ['name' => trim($a['name']), 'fee' => (int) $a['fee']])->filter(fn ($a) => $a['name'] !== '')->values();
        if ($areas->pluck('name')->map(fn ($n) => mb_strtolower($n))->duplicates()->isNotEmpty()) {
            throw ValidationException::withMessages(['areas' => 'Each area can be listed once.']);
        }
        if ($data['enabled'] && $areas->isEmpty() && ($data['flat_fee'] ?? null) === null) {
            throw ValidationException::withMessages(['flat_fee' => 'Set a delivery fee, or add the areas you deliver to. Use 0 for free delivery.']);
        }

        $site->forceFill(['delivery' => [
            'enabled' => (bool) $data['enabled'],
            'flat_fee' => $data['flat_fee'] ?? null,
            'areas' => $areas->all(),
            'fee_pay' => $data['fee_pay'],
            'eta' => trim((string) ($data['eta'] ?? '')),
        ]])->save();

        return response()->json(['data' => \App\Support\SiteDelivery::for($site->fresh())]);
    }

    /** GET /api/me/site/kitchen : the saved rules, and how the shop looks to a customer right now. */
    public function kitchen(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->kitchenPayload($this->mySite($request))]);
    }

    /**
     * PUT /api/me/site/kitchen : { hours_on, days: { mon: { open, from, to }, ... }, paused, paused_message, minimum_naira }
     */
    public function updateKitchen(Request $request): JsonResponse
    {
        $site = $this->mySite($request);
        $data = $request->validate([
            'hours_on' => ['required', 'boolean'],
            'days' => ['nullable', 'array'],
            'days.*.open' => ['required', 'boolean'],
            'days.*.from' => ['nullable', 'date_format:H:i'],
            'days.*.to' => ['nullable', 'date_format:H:i'],
            'paused' => ['required', 'boolean'],
            'paused_message' => ['nullable', 'string', 'max:160'],
            'minimum_naira' => ['nullable', 'integer', 'min:0', 'max:'.(\App\Support\SiteKitchen::MAX_MINIMUM / 100)],
        ]);

        if ($data['hours_on'] && ! collect($data['days'] ?? [])->contains(fn ($d) => ! empty($d['open']))) {
            throw ValidationException::withMessages(['days' => 'Open at least one day, or turn opening hours off.']);
        }

        $data['minimum'] = ! empty($data['minimum_naira']) ? (int) $data['minimum_naira'] * 100 : null;
        $site->forceFill(['kitchen' => \App\Support\SiteKitchen::clean($data)])->save();

        return response()->json(['data' => $this->kitchenPayload($site->fresh())]);
    }

    /** POST /api/me/site/kitchen/pause : { paused, message? } stops or restarts orders in one tap. */
    public function pauseKitchen(Request $request): JsonResponse
    {
        $site = $this->mySite($request);
        $data = $request->validate(['paused' => ['required', 'boolean'], 'message' => ['nullable', 'string', 'max:160']]);

        $rules = \App\Support\SiteKitchen::for($site);
        $rules['paused'] = (bool) $data['paused'];
        if (array_key_exists('message', $data)) {
            $rules['paused_message'] = (string) $data['message'];
        }
        $site->forceFill(['kitchen' => \App\Support\SiteKitchen::clean($rules)])->save();

        return response()->json(['data' => $this->kitchenPayload($site->fresh())]);
    }

    private function kitchenPayload(Site $site): array
    {
        return \App\Support\SiteKitchen::for($site) + ['status' => \App\Support\SiteKitchen::status($site)];
    }

    private function mySite(Request $request): Site
    {
        return \App\Support\OwnerSite::resolve($request);
    }
}
