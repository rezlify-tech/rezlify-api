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
 */
class OrderService
{
    public function __construct(private PaymentProvider $payments) {}

    /**
     * Start a Buy now order. If the buyer already has an unpaid order for this ad,
     * that one is returned instead of making a second.
     */
    public function place(User $buyer, Listing $listing, int $quantity, DeliveryMethod $delivery, ?string $note): Order
    {
        $this->expireStale(); // free up items from abandoned checkouts first

        $existing = Order::query()
            ->where('buyer_id', $buyer->id)
            ->where('listing_id', $listing->id)
            ->where('status', OrderStatus::PendingPayment)
            ->latest()
            ->first();
        if ($existing) {
            return $existing;
        }

        $minutes = (int) AppSettings::get('payment_expires_minutes');

        return DB::transaction(function () use ($buyer, $listing, $quantity, $delivery, $note, $minutes) {
            /** @var Listing $item */
            $item = Listing::query()->whereKey($listing->id)->lockForUpdate()->firstOrFail();
            $item->load('user.defaultPayoutAccount');

            $this->ensureBuyable($buyer, $item, $quantity, $delivery);

            $order = Order::create([
                'listing_id' => $item->id,
                'buyer_id' => $buyer->id,
                'seller_id' => $item->user_id,
                'quantity' => $quantity,
                'delivery_method' => $delivery,
                'delivery_note' => $note,
                ...Order::amountsFor($item->price * $quantity),
            ]);

            // Reserve the item(s) while the buyer pays.
            $item->forceFill(['quantity' => $item->quantity - $quantity])->save();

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

            $order->events()->create(['actor_id' => $buyer->id, 'from_status' => null, 'to_status' => OrderStatus::PendingPayment->value, 'note' => 'Order placed']);

            return $order;
        });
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

            // Last one sold: the ad is sold (through Rezlify).
            $listing = Listing::query()->whereKey($order->listing_id)->lockForUpdate()->first();
            if ($listing && $listing->quantity <= 0 && $listing->status === ListingStatus::Active) {
                $listing->markSold('rezlify');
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

            Listing::query()->whereKey($order->listing_id)->increment('quantity', (int) $order->quantity);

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
        if ($item->isFree()) {
            $fail("This item is free. Chat with the giver to arrange pickup.");
        }
        if (! $item->user?->canReceivePayments()) {
            $fail("This seller can't take payments through Rezlify yet. You can still chat with them.");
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
            $message = $conversation->messages()->create([
                'sender_id' => $order->buyer_id,
                'type' => MessageType::System,
                'body' => "Paid {$naira} with Buy now · Order {$order->reference}. The money is held by Rezlify until the buyer confirms they've received the item.",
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
