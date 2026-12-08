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
        $data = $request->validate(['status' => ['required', Rule::in(array_keys(SiteOrder::NEXT))]]);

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

    private function mySite(Request $request): Site
    {
        $shop = Shop::query()->where('user_id', $request->user()->id)->first();
        abort_unless($shop, 404, 'Set up your business page first.');
        abort_unless($shop->site, 404, 'Start your website first.');

        return $shop->site;
    }
}
