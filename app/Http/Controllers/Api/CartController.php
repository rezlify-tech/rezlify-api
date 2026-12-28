<?php

namespace App\Http\Controllers\Api;

use App\Enums\DeliveryMethod;
use App\Http\Controllers\Controller;
use App\Http\Resources\OrderResource;
use App\Models\Listing;
use App\Services\Orders\OrderService;
use App\Services\Payments\PaymentUnavailable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * A store's cart: Buy now products from one seller, paid once and held in escrow.
 * The cart itself lives in the visitor's browser; these check it and turn it into an order.
 *
 *   POST /api/cart/quote  { items: [{ listing_id, quantity }] }
 *        today's prices, what's still available (quantities trimmed to stock), the total,
 *        the delivery options every product offers, and anything that stops checkout
 *   POST /api/orders/cart { items, delivery_method, delivery_note? }   one order, one payment
 */
class CartController extends Controller
{
    public function __construct(private OrderService $orders) {}

    public function quote(Request $request): JsonResponse
    {
        $lines = $this->lines($request);
        $viewer = $request->user('sanctum');

        $listings = Listing::query()->whereIn('id', array_keys($lines))
            ->with(['user.defaultPayoutAccount', 'coverPhoto', 'shop'])
            ->get()->keyBy('id');

        $items = [];
        $sellers = [];
        foreach ($lines as $id => $wanted) {
            $l = $listings->get($id);
            if (! $l) {
                $items[] = ['listingId' => $id, 'available' => false, 'problem' => 'No longer available', 'quantity' => 0, 'maxQuantity' => 0];

                continue;
            }
            $sellers[$l->user_id] = true;
            $problem = match (true) {
                $viewer && $l->user_id === $viewer->id => "This is your own product",
                ! $l->canBuyNow() && $l->quantity <= 0 && $l->isActive() => 'Out of stock right now',
                ! $l->canBuyNow() => 'No longer available to buy here',
                \App\Services\Listings\ProductMarket::sizes($l) !== null => 'Comes in sizes. Buy it from its page',
                default => null,
            };
            $max = $problem ? 0 : min((int) $l->quantity, 20);
            $quantity = min($wanted, $max);
            $items[] = [
                'listingId' => $l->id,
                'slug' => $l->slug,
                'title' => $l->title,
                'photoUrl' => $l->coverPhoto?->url,
                'unitPrice' => (int) $l->price,
                'quantity' => $quantity,
                'maxQuantity' => $max,
                'amount' => (int) $l->price * $quantity,
                'deliveryOptions' => $l->delivery_options ?: ['meetup'],
                'available' => $problem === null,
                // Asked for more than there is: trimmed to what's left.
                'trimmed' => $problem === null && $quantity < $wanted,
                'problem' => $problem,
            ];
        }

        $ok = array_values(array_filter($items, fn ($i) => $i['available']));
        $delivery = $ok ? array_values(array_intersect(['meetup', 'seller_delivery'], ...array_map(fn ($i) => $i['deliveryOptions'], $ok))) : [];
        $problems = [];
        if (count($sellers) > 1) {
            $problems[] = 'A cart holds products from one store.';
        }
        if ($ok && ! $delivery) {
            $problems[] = "These products can't come together: some are pick-up only and others delivery only. Check them out separately.";
        }

        $first = $listings->first();

        return response()->json([
            'items' => $items,
            'store' => $first ? [
                'sellerId' => $first->user_id,
                'name' => $first->shop?->name ?? $first->user?->name,
                'slug' => $first->shop?->slug,
            ] : null,
            'total' => array_sum(array_column($ok, 'amount')),
            'count' => array_sum(array_column($ok, 'quantity')),
            'deliveryOptions' => $delivery,
            'problems' => $problems,
            'canCheckout' => $ok && ! $problems,
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $request->validate([
            'delivery_method' => ['required', Rule::enum(DeliveryMethod::class)],
            'delivery_note' => ['nullable', 'string', 'max:500'],
        ], ['delivery_method.required' => 'Choose how you want to get your order.']);
        $lines = $this->lines($request);

        try {
            $order = $this->orders->placeCart(
                $request->user(),
                $lines,
                DeliveryMethod::from($request->input('delivery_method')),
                $request->input('delivery_note'),
            );
        } catch (PaymentUnavailable $e) {
            report($e);
            abort(503, "We can't take payments right now. Please try again in a few minutes.");
        }

        return (new OrderResource($order->load(OrderController::RELATIONS)))->response()->setStatusCode(201);
    }

    /** @return array<string, int> listing id => quantity, in the order they were added (repeats added up) */
    private function lines(Request $request): array
    {
        $request->validate([
            'items' => ['required', 'array', 'min:1', 'max:'.OrderService::CART_MAX_ITEMS],
            'items.*.listing_id' => ['required', 'string', 'size:26'],
            'items.*.quantity' => ['required', 'integer', 'min:1', 'max:20'],
        ], [
            'items.required' => 'Your cart is empty.',
            'items.max' => 'A cart can hold up to '.OrderService::CART_MAX_ITEMS.' different products.',
        ]);

        $lines = [];
        foreach ($request->input('items') as $line) {
            $id = (string) $line['listing_id'];
            $lines[$id] = min(20, ($lines[$id] ?? 0) + (int) $line['quantity']);
        }

        return $lines;
    }
}
