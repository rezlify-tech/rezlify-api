<?php

namespace App\Http\Controllers\Api\Admin;

use App\Enums\OrderStatus;
use App\Http\Controllers\Controller;
use App\Http\Resources\AdminOrderResource;
use App\Models\Conversation;
use App\Models\Order;
use App\Support\MessagePayload;
use App\Services\Orders\OrderSettlement;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * Staff view of Buy now orders. Mainly for disputes: read both sides, then pay the seller or refund the buyer.
 */
class OrderDisputeController extends Controller
{
    private const RELATIONS = ['listing.coverPhoto', 'buyer', 'seller', 'payout', 'dispute.opener', 'events.actor'];

    public function __construct(private OrderSettlement $settlement) {}

    /** GET /api/admin/orders?status=disputed|payout_failed|all&q= */
    public function index(Request $request): AnonymousResourceCollection
    {
        $status = (string) $request->query('status', 'disputed');
        $term = trim((string) $request->query('q'));

        $orders = Order::query()
            ->with(self::RELATIONS)
            ->when($status === 'disputed', fn ($q) => $q->where('status', OrderStatus::Disputed))
            ->when($status === 'payout_failed', fn ($q) => $q
                ->whereIn('status', [OrderStatus::Confirmed, OrderStatus::Disputed])
                ->whereHas('payout', fn ($p) => $p->where('status', 'failed')))
            ->when($term !== '', fn ($q) => $q->where(fn ($w) => $w
                ->whereLike('reference', "%{$term}%")
                ->orWhereHas('buyer', fn ($u) => $u->whereLike('email', "%{$term}%")->orWhereLike('name', "%{$term}%"))
                ->orWhereHas('seller', fn ($u) => $u->whereLike('email', "%{$term}%")->orWhereLike('name', "%{$term}%"))))
            ->orderBy('updated_at', $status === 'disputed' ? 'asc' : 'desc') // oldest dispute first
            ->paginate(20)
            ->withQueryString();

        return AdminOrderResource::collection($orders);
    }

    /** GET /api/admin/orders/{id}: the order plus the buyer–seller chat (the main evidence in a dispute). */
    public function show(string $id): AdminOrderResource
    {
        $order = Order::with(self::RELATIONS)->findOrFail($id);

        $conversation = Conversation::where('listing_id', $order->listing_id)->where('buyer_id', $order->buyer_id)->first();
        $messages = $conversation
            ? $conversation->messages()->with('replyTo')->latest('id')->limit(200)->get()->reverse()->values()
            : collect();

        return (new AdminOrderResource($order))->additional([
            'chat' => $messages->map(fn ($m) => MessagePayload::make($m) + [
                // Staff see what was deleted, so nobody can hide what they said.
                'originalBody' => $m->isUnsent() ? $m->body : null,
            ]),
        ]);
    }

    /** POST /api/admin/orders/{id}/resolve { outcome: release|refund, note } */
    public function resolve(Request $request, string $id): AdminOrderResource
    {
        $data = $request->validate([
            'outcome' => ['required', 'in:release,refund'],
            'note' => ['required', 'string', 'min:5', 'max:1000'],
        ], [
            'outcome.required' => 'Choose who gets the money.',
            'note.required' => 'Add a short note explaining the decision.',
        ]);

        $order = Order::findOrFail($id);
        $this->settlement->resolve($order, $request->user(), $data['outcome'], $data['note']);

        return new AdminOrderResource($order->refresh()->load(self::RELATIONS));
    }
}
