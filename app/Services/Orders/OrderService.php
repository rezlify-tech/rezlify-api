<?php

namespace App\Services\Orders;

use App\Enums\DeliveryMethod;
use App\Enums\ListingStatus;
use App\Enums\MessageType;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Events\MessageSent;
use App\Models\Conversation;
use App\Models\LedgerEntry;
use App\Models\Listing;
use App\Services\Listings\ProductMarket;
use App\Models\Order;
use App\Models\Payment;
use App\Models\User;
use App\Services\Payments\IncomingPayment;
use App\Services\Payments\PaymentProvider;
use App\Support\AppSettings;
use App\Support\Emails;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Buy now, step one: create the order, reserve the item, take the buyer's payment into escrow.
 * (Handover, confirmation and payouts come next.)
 *
 * A cart order is the same, for several products from one store: one payment held in escrow,
 * one delivery, one confirmation (see placeCart).
 */
class OrderService
{
    public function __construct(private PaymentProvider $payments) {}

    /**
     * Start a Buy now order. If the buyer already has an unpaid order for this ad,
     * that one is returned instead of making a second.
     */
    public function place(User $buyer, Listing $listing, int $quantity, DeliveryMethod $delivery, ?string $note, ?string $size = null): Order
    {
        $this->expireStale(); // free up items from abandoned checkouts first

        $existing = Order::query()
            ->where('buyer_id', $buyer->id)
            ->where('listing_id', $listing->id)
            ->where('status', OrderStatus::PendingPayment)
            ->latest()
            ->first();
        if ($existing) {
            if (($size === null || $existing->size === $size) && (int) $existing->quantity === $quantity) {
                return $existing;
            }
            // They went back and changed the size or the quantity: what the first one held goes back on sale.
            $this->cancel($existing, $buyer, 'The size or quantity was changed');
        }

        $minutes = (int) AppSettings::get('payment_expires_minutes');

        return DB::transaction(function () use ($buyer, $listing, $quantity, $delivery, $note, $minutes, $size) {
            ProductMarket::lockProducts([$listing->id]);
            /** @var Listing $item */
            $item = Listing::query()->whereKey($listing->id)->lockForUpdate()->firstOrFail();
            $item->load('user.defaultPayoutAccount');

            $this->ensureBuyable($buyer, $item, $quantity, $delivery);

            $sizes = ProductMarket::sizes($item);
            if ($sizes === null) {
                $size = null;
            } else {
                $picked = collect($sizes)->firstWhere('label', $size);
                if (! $picked) {
                    throw new HttpException(422, 'Choose a size.');
                }
                if ($picked['left'] < $quantity) {
                    throw new HttpException(409, $picked['left'] > 0 ? "Only {$picked['left']} left in size {$size}." : "Size {$size} is sold out.");
                }
            }

            $order = Order::create([
                'listing_id' => $item->id,
                'buyer_id' => $buyer->id,
                'seller_id' => $item->user_id,
                'quantity' => $quantity,
                'delivery_method' => $delivery,
                'delivery_note' => $note,
                'size' => $size,
                ...\App\Support\BuyNow::amounts($item->price * $quantity),
            ]);

            // Reserve the item(s) while the buyer pays.
            $item->forceFill(['quantity' => $item->quantity - $quantity])->save();
            ProductMarket::quantitiesChanged([$item->id]);
            if ($size !== null) {
                ProductMarket::sizeMoved($item, $size, -$quantity);
            }

            $this->openPayment($order, $minutes);
            $order->events()->create(['actor_id' => $buyer->id, 'from_status' => null, 'to_status' => OrderStatus::PendingPayment->value, 'note' => 'Order placed']);

            return $order;
        });
    }

    /** Most different products in one cart. */
    public const CART_MAX_ITEMS = 20;

    /**
     * A cart from one store: several Buy now products, one payment, one delivery.
     * $lines is [listing id => quantity] in the order the buyer added them.
     * If the buyer already has an unpaid cart order with exactly these products, that one is returned;
     * an unpaid cart order from the same store with different products is cancelled first (its items go back).
     */
    public function placeCart(User $buyer, array $lines, DeliveryMethod $delivery, ?string $note): Order
    {
        $lines = array_filter(array_map('intval', $lines), fn ($q) => $q > 0);
        if (! $lines) {
            throw new HttpException(422, 'Your cart is empty.');
        }
        if (count($lines) > self::CART_MAX_ITEMS) {
            throw new HttpException(422, 'A cart can hold up to '.self::CART_MAX_ITEMS.' different products.');
        }

        // One product: an ordinary Buy now order.
        if (count($lines) === 1) {
            $listing = Listing::find(array_key_first($lines));
            if (! $listing) {
                throw new HttpException(410, 'This item is no longer available.');
            }

            return $this->place($buyer, $listing, reset($lines), $delivery, $note);
        }

        $this->expireStale();

        $wanted = $lines;
        ksort($wanted);
        $pending = Order::query()
            ->where('buyer_id', $buyer->id)
            ->where('status', OrderStatus::PendingPayment)
            ->where('item_count', '>', 1)
            ->with('items')
            ->get();
        foreach ($pending as $order) {
            $had = $order->items->pluck('quantity', 'listing_id')->map(fn ($q) => (int) $q)->all();
            ksort($had);
            if ($had === $wanted && $order->delivery_method === $delivery) {
                return $order;
            }
        }

        $minutes = (int) AppSettings::get('payment_expires_minutes');

        return DB::transaction(function () use ($buyer, $lines, $delivery, $note, $minutes, $pending) {
            ProductMarket::lockProducts(array_merge(array_keys($lines), $pending->flatMap(fn (Order $old) => array_keys($old->lines()))->all()));
            // Lock in a fixed order so two checkouts can't wait on each other.
            $items = Listing::query()->whereIn('id', array_keys($lines))->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            if ($items->count() !== count($lines)) {
                throw new HttpException(410, 'Something in your cart is no longer available. Remove it and try again.');
            }
            $items->load('user.defaultPayoutAccount');

            $sellers = $items->pluck('user_id')->unique();
            if ($sellers->count() > 1) {
                throw new HttpException(422, 'A cart holds products from one store. Check out each store on its own.');
            }

            // The same store's older unpaid cart: close it so its items are free again.
            foreach ($pending->where('seller_id', $sellers->first()) as $old) {
                $this->cancel($old, $buyer, 'Replaced by a new cart');
                foreach ($old->lines() as $id => $q) {
                    if ($items->has($id)) {
                        $items[$id]->quantity += $q;
                    }
                }
            }

            foreach ($lines as $id => $quantity) {
                $this->ensureBuyable($buyer, $items[$id], $quantity, $delivery);
                if (ProductMarket::sizes($items[$id]) !== null) {
                    throw new HttpException(422, "{$items[$id]->title} comes in sizes. Buy it on its own from its page.");
                }
            }

            $first = $items[array_key_first($lines)];
            $total = collect($lines)->sum(fn ($q, $id) => $items[$id]->price * $q);

            $order = Order::create([
                'listing_id' => $first->id,
                'buyer_id' => $buyer->id,
                'seller_id' => $first->user_id,
                'quantity' => array_sum($lines),
                'item_count' => count($lines),
                'delivery_method' => $delivery,
                'delivery_note' => $note,
                ...\App\Support\BuyNow::amounts($total),
            ]);

            foreach ($lines as $id => $quantity) {
                $item = $items[$id];
                $order->items()->create(['listing_id' => $id, 'quantity' => $quantity, 'unit_price' => $item->price, 'title' => mb_substr($item->title, 0, 160)]);
                // Reserve it while the buyer pays.
                Listing::query()->whereKey($id)->decrement('quantity', $quantity);
            }
            ProductMarket::quantitiesChanged(array_keys($lines));

            $this->openPayment($order, $minutes);
            $order->events()->create(['actor_id' => $buyer->id, 'from_status' => null, 'to_status' => OrderStatus::PendingPayment->value, 'note' => 'Order placed ('.count($lines).' products)']);

            return $order;
        });
    }

    /** The buyer's account to pay into, open for the time limit. */
    private function openPayment(Order $order, int $minutes): void
    {
        if (\App\Support\BuyNow::viaPaystack()) {
            app(\App\Services\Payments\BuyNowPayments::class)->open($order, now()->addMinutes($minutes));

            return;
        }

        $account = $this->payments->createAccount($order, $order->item_amount, now()->addMinutes($minutes));

        $order->payments()->create([
            'provider' => (string) config('rezlify.payments.provider'),
            'provider_reference' => $account->reference,
            'virtual_account_number' => $account->accountNumber,
            'virtual_account_bank' => $account->bankName,
            'amount' => $order->item_amount,
            'status' => PaymentStatus::Pending,
            'expires_at' => $account->expiresAt,
            'payload' => ['account_name' => $account->accountName],
        ]);
    }

    /**
     * Money arrived. Safe to call more than once for the same payment (notifications repeat).
     * Returns the order.
     */
    public function markPaid(Payment $payment, IncomingPayment $incoming): Order
    {
        return DB::transaction(function () use ($payment, $incoming) {
            /** @var Payment $payment */
            $payment = Payment::query()->whereKey($payment->id)->lockForUpdate()->firstOrFail();
            $order = $payment->order;

            if ($payment->status === PaymentStatus::Successful) {
                return $order; // already handled
            }

            $payload = array_merge($payment->payload ?? [], ['received' => $incoming->amount, 'raw' => $incoming->raw]);

            // Paid too little: keep waiting (they may send the rest), and let support see it.
            if ($incoming->amount < $payment->amount) {
                $payment->forceFill(['payload' => $payload + ['underpaid' => true]])->save();

                return $order;
            }

            $payment->forceFill(['status' => PaymentStatus::Successful, 'paid_at' => now(), 'payload' => $payload])->save();

            // Money is now in escrow (whatever happens to the order next).
            LedgerEntry::create([
                'order_id' => $order->id,
                'account' => 'escrow',
                'direction' => 'credit',
                'amount' => $incoming->amount,
                'description' => "Payment for {$order->reference}",
            ]);

            if ($order->status !== OrderStatus::PendingPayment) {
                // Paid after the order expired or was cancelled: held for a refund.
                $order->events()->create([
                    'from_status' => $order->status->value,
                    'to_status' => $order->status->value,
                    'note' => 'Payment arrived after the order closed. Needs a refund.',
                ]);

                return $order;
            }

            $order->transitionTo(OrderStatus::Paid, null, 'Payment received');

            // The buyer's release code (they give it to the seller once happy with the item).
            $order->forceFill(['release_code' => str_pad((string) random_int(0, 999_999), 6, '0', STR_PAD_LEFT)])->save();

            // Last one sold: the ad is sold (through Rezlify). Every product of a cart.
            foreach (array_keys($order->lines()) as $listingId) {
                $listing = Listing::query()->whereKey($listingId)->lockForUpdate()->first();
                if ($listing && $listing->quantity <= 0 && $listing->status === ListingStatus::Active) {
                    $listing->markSold('rezlify');
                }
            }

            DB::afterCommit(function () use ($order) {
                $fresh = $order->fresh();
                $this->tellSeller($fresh);
                Emails::orderPaid($fresh);
            });

            return $order;
        });
    }

    /** Buyer cancels before paying. Puts the item back. */
    public function cancel(Order $order, ?User $actor, string $note): Order
    {
        return DB::transaction(function () use ($order, $actor, $note) {
            $order->transitionTo(OrderStatus::Cancelled, $actor, $note);

            $order->payments()->where('status', PaymentStatus::Pending)->update(['status' => PaymentStatus::Expired]);

            ProductMarket::lockProducts(array_keys($order->lines()));
            foreach ($order->lines() as $listingId => $quantity) {
                Listing::query()->whereKey($listingId)->increment('quantity', $quantity);
            }
            ProductMarket::quantitiesChanged(array_keys($order->lines()));
            if ($order->size !== null) {
                ProductMarket::sizeMoved($order->listing, $order->size, (int) $order->quantity);
            }

            return $order;
        });
    }

    /** Unpaid orders past their time limit: cancel them and put the items back. */
    public function expireStale(): int
    {
        $stale = Order::query()
            ->where('status', OrderStatus::PendingPayment)
            ->whereHas('payments', fn ($q) => $q->where('status', PaymentStatus::Pending)->where('expires_at', '<', now()))
            ->get();

        foreach ($stale as $order) {
            // One last check: maybe the money arrived and the notification is late.
            $payment = $order->payments()->where('status', PaymentStatus::Pending)->latest('id')->first();
            if ($payment?->provider === \App\Services\Payments\BuyNowPayments::PROVIDER) {
                $seen = app(\App\Services\Payments\BuyNowPayments::class)->sync($payment);
                // Can't ask Paystack just now: leave it for the next run.
                if (! in_array($seen, ['success', 'unknown'], true)) {
                    $this->cancel($order, null, 'Not paid in time');
                }

                continue;
            }
            $incoming = $payment ? $this->payments->confirm((string) $payment->provider_reference) : null;
            if ($payment && $incoming) {
                $this->markPaid($payment, $incoming);

                continue;
            }

            $this->cancel($order, null, 'Not paid in time');
        }

        return $stale->count();
    }

    /* -------------------------------- helpers -------------------------------- */

    private function ensureBuyable(User $buyer, Listing $item, int $quantity, DeliveryMethod $delivery): void
    {
        $fail = fn (string $message, int $status = 422) => throw new HttpException($status, $message);

        if ($item->user_id === $buyer->id) {
            $fail("This is your own ad, so you can't buy it.");
        }
        if (! $buyer->isActive()) {
            $fail("Your account can't place orders right now. Please contact support.", 403);
        }
        if ($item->status !== ListingStatus::Active || $item->published_at === null) {
            $fail('This item is no longer available.', 410);
        }
        if (\App\Support\ChatOnly::is($item)) {
            $fail("Vehicles and parts aren't paid for on Rezlify. Chat or call the seller.");
        }
        if (! \App\Support\BuyNow::open()) {
            $fail("Buy now isn't open yet. You can still chat with the seller.");
        }
        if (! $item->user?->canReceivePayments()) {
            $fail("This seller can't take payments through Rezlify yet. You can still chat with them.");
        }
        if ($quantity > \App\Support\BulkBuy::limit($item)) {
            $fail('You can order up to '.\App\Support\BulkBuy::limit($item).' at once.');
        }
        if ($item->quantity < $quantity) {
            $fail($item->quantity > 0
                ? "Only {$item->quantity} left. Reduce the quantity and try again."
                : 'Someone is already paying for this item. Check back in a few minutes.', 409);
        }
        if (! in_array($delivery->value, $item->delivery_options ?: ['meetup'], true)) {
            $fail("The seller doesn't offer that delivery option for this item.");
        }
        if ($buyer->hasBlocked($item->user) || $item->user->hasBlocked($buyer)) {
            $fail("You can't buy from this seller.", 403);
        }
    }

    /** A note in the buyer–seller chat, so the seller sees it straight away. */
    private function tellSeller(Order $order): void
    {
        try {
            $conversation = Conversation::firstOrCreate(
                ['listing_id' => $order->listing_id, 'buyer_id' => $order->buyer_id],
                ['seller_id' => $order->seller_id],
            );

            $naira = '₦'.number_format(intdiv($order->item_amount, 100));
            $what = $order->isCart() ? "{$order->item_count} products ({$order->quantity} items)" : ($order->size ? "Buy now, size {$order->size}" : 'Buy now');
            $message = $conversation->messages()->create([
                'sender_id' => $order->buyer_id,
                'type' => MessageType::System,
                'body' => "Paid {$naira} for {$what} · Order {$order->reference}. The money is held by Rezlify until the buyer confirms they've received ".($order->isCart() ? 'everything.' : 'the item.'),
                'meta' => ['kind' => 'order', 'orderId' => $order->id, 'status' => 'paid'],
            ]);

            // The buyer caused it, so it isn't "unread" for them.
            $conversation->refresh()->markReadBy($order->buyer);

            broadcast(new MessageSent($message, $conversation->buyer_id, $conversation->seller_id));
        } catch (\Throwable $e) {
            report($e); // the order is paid either way; the note is a courtesy
        }
    }
}
