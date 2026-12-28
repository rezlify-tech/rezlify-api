<?php

namespace App\Http\Controllers\Api;

use App\Enums\DeliveryMethod;
use App\Enums\DisputeReason;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Http\Controllers\Controller;
use App\Http\Resources\OrderResource;
use App\Models\Listing;
use App\Models\Order;
use App\Models\Payment;
use App\Services\Orders\OrderService;
use App\Services\Orders\OrderSettlement;
use App\Services\Payments\FakePaymentProvider;
use App\Services\Payments\PaymentProvider;
use App\Services\Payments\PaymentUnavailable;
use App\Support\OrderReceipt;
use App\Support\ReceiptCode;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Validation\Rule;

/**
 * Buy now: placing orders, paying into escrow, seeing your orders, and everything after payment.
 */
class OrderController extends Controller
{
    public const RELATIONS = ['listing.coverPhoto', 'buyer', 'seller', 'payments', 'payout', 'dispute', 'review'];

    public function __construct(private OrderService $orders, private OrderSettlement $settlement) {}

    /** POST /api/orders  { listing_id, quantity?, delivery_method, delivery_note? } */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'listing_id' => ['required', 'string'],
            'quantity' => ['nullable', 'integer', 'min:1', 'max:'.\App\Support\BulkBuy::BULK],
            'delivery_method' => ['required', Rule::enum(DeliveryMethod::class)],
            'delivery_note' => ['nullable', 'string', 'max:500'],
            'size' => ['nullable', 'string', 'max:12'],
        ], ['delivery_method.required' => 'Choose how you want to get the item.']);

        $listing = Listing::find($data['listing_id']);
        if (! $listing) {
            abort(404, 'This item is no longer available.');
        }

        try {
            $order = $this->orders->place(
                $request->user(),
                $listing,
                (int) ($data['quantity'] ?? 1),
                DeliveryMethod::from($data['delivery_method']),
                $data['delivery_note'] ?? null,
                $data['size'] ?? null,
            );
        } catch (PaymentUnavailable $e) {
            report($e);
            abort(503, "We can't take payments right now. Please try again in a few minutes.");
        }

        return (new OrderResource($order->load(self::RELATIONS)))->response()->setStatusCode(201);
    }

    /** GET /api/orders/{id} (buyer or seller only) */
    public function show(Request $request, string $id): OrderResource
    {
        $order = $this->findFor($request, $id);

        // If time ran out, close it now rather than waiting for the scheduler.
        if ($order->status === OrderStatus::PendingPayment) {
            // Just back from Paystack? Ask now (at most every few seconds), rather than wait for the notice.
            $payment = $order->payments()->where('status', PaymentStatus::Pending)->latest('id')->first();
            if ($payment?->provider === \App\Services\Payments\BuyNowPayments::PROVIDER && \Illuminate\Support\Facades\Cache::add("buynow-ask:{$payment->id}", 1, 5)) {
                app(\App\Services\Payments\BuyNowPayments::class)->sync($payment);
            }
            $this->orders->expireStale();
            $order->refresh();
        }

        return new OrderResource($order->load(self::RELATIONS));
    }

    /** GET /api/me/orders?role=buying|selling */
    public function index(Request $request): AnonymousResourceCollection
    {
        $me = $request->user();
        $role = $request->query('role') === 'selling' ? 'seller_id' : 'buyer_id';

        $orders = Order::query()
            ->where($role, $me->id)
            ->with(self::RELATIONS)
            ->latest()
            ->paginate(20)
            ->withQueryString();

        return OrderResource::collection($orders);
    }

    /** POST /api/orders/{id}/cancel: the buyer changes their mind before paying. */
    public function cancel(Request $request, string $id): OrderResource
    {
        $order = $this->findFor($request, $id);

        if (! $order->isBuyer($request->user())) {
            abort(403, 'Only the buyer can cancel before paying.');
        }
        if ($order->status !== OrderStatus::PendingPayment) {
            abort(422, 'This order can no longer be cancelled here.');
        }

        $this->orders->cancel($order, $request->user(), 'Cancelled by buyer');

        return new OrderResource($order->refresh()->load(self::RELATIONS));
    }

    /**
     * POST /api/webhooks/payments/{provider}: the payment provider tells us money arrived.
     * We never trust the notification alone: we ask the provider to confirm before marking paid.
     */
    public function webhook(Request $request, PaymentProvider $provider, string $name): JsonResponse
    {
        if ($name !== config('rezlify.payments.provider')) {
            abort(404);
        }

        $notice = $provider->parseWebhook($request);
        if (! $notice) {
            return response()->json(['ok' => false], 400);
        }

        $confirmed = $provider->confirm($notice->reference);
        $payment = Payment::where('provider_reference', $notice->reference)->first();

        // Not an order: it may be a payment for a booking.
        if ($confirmed && ! $payment) {
            $bookingPayment = \App\Models\BookingPayment::where('provider_reference', $notice->reference)->first();
            if ($bookingPayment) {
                app(\App\Services\Bookings\BookingMoney::class)->markPaid($bookingPayment, $confirmed);

                return response()->json(['ok' => true]);
            }
        }

        if (! $confirmed || ! $payment) {
            report(new \RuntimeException("Unconfirmed or unknown payment notice: {$notice->reference}"));

            return response()->json(['ok' => false], 202);
        }

        $this->orders->markPaid($payment, $confirmed);

        return response()->json(['ok' => true]);
    }

    /**
     * POST /api/orders/{id}/simulate-payment: local testing only (fake provider, never in production).
     * Pretends the buyer transferred the exact amount.
     */
    public function simulatePayment(Request $request, string $id): OrderResource
    {
        if (! app()->environment(['local', 'testing']) || config('rezlify.payments.provider') !== 'fake') {
            abort(404);
        }

        $order = $this->findFor($request, $id);
        $payment = $order->payments()->where('status', PaymentStatus::Pending)->latest('id')->firstOrFail();

        FakePaymentProvider::pay((string) $payment->provider_reference, $payment->amount);
        abort_if($payment->provider !== 'fake', 404);
        $confirmed = app(PaymentProvider::class)->confirm((string) $payment->provider_reference);
        $this->orders->markPaid($payment, $confirmed);

        return new OrderResource($order->refresh()->load(self::RELATIONS));
    }

    /** POST /api/orders/{id}/handed-over: seller has given or sent the item. */
    public function handedOver(Request $request, string $id): OrderResource
    {
        $order = $this->settlement->markHandedOver($this->findFor($request, $id), $request->user());

        return $this->present($order);
    }

    /** POST /api/orders/{id}/confirm: buyer has the item and is happy. Pays the seller. */
    public function confirm(Request $request, string $id): OrderResource
    {
        $order = $this->settlement->confirmByBuyer($this->findFor($request, $id), $request->user());

        return $this->present($order);
    }

    /** POST /api/orders/{id}/release-code { code }: seller enters the buyer's code at a meetup. */
    public function releaseCode(Request $request, string $id): OrderResource
    {
        $data = $request->validate(
            ['code' => ['required', 'digits:6']],
            ['code.required' => "Enter the buyer's 6-digit code.", 'code.digits' => 'The code is 6 digits.'],
        );

        $order = $this->settlement->confirmWithCode($this->findFor($request, $id), $request->user(), $data['code']);

        return $this->present($order);
    }

    /** POST /api/orders/{id}/dispute { reason, description }: buyer reports a problem. */
    public function dispute(Request $request, string $id): OrderResource
    {
        $data = $request->validate([
            'reason' => ['required', Rule::enum(DisputeReason::class)],
            'description' => ['required', 'string', 'min:10', 'max:2000'],
        ], [
            'reason.required' => 'Choose what went wrong.',
            'description.required' => 'Tell us what happened.',
            'description.min' => 'Tell us a little more about what happened.',
        ]);

        $order = $this->settlement->dispute(
            $this->findFor($request, $id),
            $request->user(),
            DisputeReason::from($data['reason']),
            $data['description'],
        );

        return $this->present($order);
    }

    /** POST /api/orders/{id}/refund: seller can't deliver; the buyer gets everything back. */
    public function refund(Request $request, string $id): OrderResource
    {
        $order = $this->settlement->refundBySeller($this->findFor($request, $id), $request->user());

        return $this->present($order);
    }

    private function present(Order $order): OrderResource
    {
        return new OrderResource($order->refresh()->load(self::RELATIONS));
    }

    /**
     * GET /api/orders/{id}/receipt: a receipt once the buyer has paid, for the buyer or the seller.
     * The seller's copy also shows the Rezlify fee and what they receive. Amounts in whole naira.
     */
    public function receipt(Request $request, string $id): JsonResponse
    {
        $order = $this->findFor($request, $id)->load(['listing.shop', 'listing.city', 'listing.state', 'buyer', 'seller', 'payout']);
        abort_unless($order->paid_at !== null, 404, 'There\'s no receipt until the order is paid.');
        $isSeller = $order->seller_id === $request->user()->id;
        $naira = fn (int $kobo) => intdiv($kobo, 100);
        $code = ReceiptCode::forOrder($order);

        return response()->json(['data' => [
            'reference' => $order->reference,
            'status' => $order->status->value,
            'viewer' => $isSeller ? 'seller' : 'buyer',
            'item' => ['title' => $order->withSize($order->listing?->title), 'slug' => $order->listing?->slug, 'id' => $order->listing?->id],
            'quantity' => $order->quantity,
            'seller' => ['name' => OrderReceipt::sellerName($order), 'shopSlug' => OrderReceipt::shopSlug($order), 'place' => OrderReceipt::place($order)],
            'buyer' => ['name' => $order->buyer?->name],
            'delivery' => OrderReceipt::delivery($order),
            'paid' => $naira($order->item_amount),
            'fee' => $isSeller ? $naira($order->fee_amount) : null,
            'processorFee' => $isSeller ? $order->processor_fee / 100 : null,
            'sellerAmount' => $isSeller ? $naira($order->seller_amount) : null,
            'refunded' => OrderReceipt::refunded($order),
            'paidAt' => $order->paid_at?->toIso8601String(),
            'handedOverAt' => $order->handed_over_at?->toIso8601String(),
            'completedAt' => ($order->released_at ?? $order->confirmed_at)?->toIso8601String(),
            'paidOutAt' => $isSeller ? $order->payout?->sent_at?->toIso8601String() : null,
            'refundedAt' => $order->refunded_at?->toIso8601String(),
            'verifyCode' => $code,
            'verifyUrl' => ReceiptCode::url($code),
        ]]);
    }

    private function findFor(Request $request, string $id): Order
    {
        $me = $request->user();
        $order = Order::find($id);

        if (! $order || ($order->buyer_id !== $me->id && $order->seller_id !== $me->id)) {
            abort(404, 'Order not found.');
        }

        return $order;
    }
}
