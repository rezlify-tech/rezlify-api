<?php

namespace App\Services\Orders;

use App\Enums\DisputeReason;
use App\Enums\DisputeStatus;
use App\Enums\ListingStatus;
use App\Enums\MessageType;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Enums\PayoutStatus;
use App\Events\MessageSent;
use App\Models\Conversation;
use App\Models\Dispute;
use App\Models\LedgerEntry;
use App\Models\Listing;
use App\Models\Order;
use App\Models\Payout;
use App\Models\User;
use App\Services\Payments\BuyNowPayments;
use App\Services\Payments\Paystack;
use App\Services\Payments\PaystackTransfers;
use App\Services\Payments\TransferResult;
use App\Services\Payments\PaymentProvider;
use App\Services\Payments\PaymentUnavailable;
use App\Support\AppSettings;
use App\Support\Emails;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Buy now, after payment: handover, the release code, confirmation, payouts to sellers,
 * disputes and refunds. Every money movement is written to the ledger.
 *
 *   paid ──handed over──▶ handed_over ──buyer confirms / code / 48h──▶ confirmed ──payout──▶ released
 *     │                         │
 *     └──seller can't deliver── refunded        disputed ──moderator──▶ released | refunded
 */
class OrderSettlement
{
    public function __construct(private PaymentProvider $payments) {}

    /** Seller: "I've handed it over / sent it." Starts the auto-release timer. */
    public function markHandedOver(Order $order, User $seller): Order
    {
        $this->require($order->isSeller($seller), 'Only the seller can do this.', 403);
        $this->require($order->status === OrderStatus::Paid, 'This order is not waiting for handover.');

        $order->transitionTo(OrderStatus::HandedOver, $seller, 'Seller handed over the item');

        $hours = $order->autoReleaseHours();
        $this->note($order, "Seller marked order {$order->reference} as handed over. If there's a problem, report it within {$hours} hours. Otherwise the money is released to the seller.");
        Emails::orderHandedOver($order, $hours);

        return $order;
    }

    /** Buyer: "I've got it and I'm happy." Releases the money to the seller. */
    public function confirmByBuyer(Order $order, User $buyer): Order
    {
        $this->require($order->isBuyer($buyer), 'Only the buyer can confirm.', 403);
        $this->require(in_array($order->status, [OrderStatus::Paid, OrderStatus::HandedOver], true), 'This order cannot be confirmed now.');

        return $this->confirm($order, $buyer, 'Buyer confirmed receipt');
    }

    /** Seller at a meetup: enters the buyer's 6-digit code. Same as the buyer confirming. */
    public function confirmWithCode(Order $order, User $seller, string $code): Order
    {
        $this->require($order->isSeller($seller), 'Only the seller can enter the code.', 403);
        $this->require(in_array($order->status, [OrderStatus::Paid, OrderStatus::HandedOver], true), 'This order cannot be confirmed now.');

        $limit = (int) AppSettings::get('release_code_attempts');
        $this->require($order->release_code_attempts < $limit, 'Too many wrong codes. Ask the buyer to tap "I\'ve received it" in their app instead.', 429);

        if (! $order->release_code || ! hash_equals($order->release_code, $code)) {
            $order->increment('release_code_attempts');
            $left = $limit - $order->release_code_attempts;
            throw new HttpException(422, $left > 0 ? "That code isn't right. {$left} ".($left === 1 ? 'try' : 'tries').' left.' : 'Too many wrong codes. Ask the buyer to tap "I\'ve received it" in their app instead.');
        }

        return $this->confirm($order, $seller, 'Confirmed with the buyer\'s release code');
    }

    /** No complaint within the time limit after handover: release automatically. */
    public function releaseDue(): int
    {
        $count = 0;
        foreach (Order::query()->dueForAutoRelease()->get() as $order) {
            $this->confirm($order, null, 'Released automatically: no problem reported in time');
            $count++;
        }

        return $count;
    }

    /** Buyer: something's wrong. Freezes the money until a moderator decides. */
    public function dispute(Order $order, User $buyer, DisputeReason $reason, string $description): Order
    {
        $this->require($order->isBuyer($buyer), 'Only the buyer can report a problem.', 403);
        $this->require(in_array($order->status, [OrderStatus::Paid, OrderStatus::HandedOver], true), 'This order can no longer be disputed.');

        DB::transaction(function () use ($order, $buyer, $reason, $description) {
            $order->transitionTo(OrderStatus::Disputed, $buyer, 'Buyer reported a problem: '.$reason->value);
            $dispute = new Dispute(['order_id' => $order->id, 'opened_by' => $buyer->id, 'reason' => $reason, 'description' => $description]);
            $dispute->forceFill(['status' => DisputeStatus::Open])->save();
        });

        $this->note($order, "The buyer reported a problem with order {$order->reference}. The money is on hold while our team looks into it. We'll contact you both.");
        Emails::disputeOpened($order, $reason->label());

        return $order;
    }

    /** Seller can't deliver (sold elsewhere, damaged…): full refund to the buyer, item back on sale. */
    public function refundBySeller(Order $order, User $seller): Order
    {
        $this->require($order->isSeller($seller), 'Only the seller can do this.', 403);
        $this->require($order->status === OrderStatus::Paid, 'You can only refund before handing the item over. Contact support if you need help.');

        return $this->refund($order, $seller, 'Seller could not fulfil the order');
    }

    /** Moderator decides a dispute: pay the seller, or refund the buyer. */
    public function resolve(Order $order, User $moderator, string $outcome, string $note): Order
    {
        $this->require($order->status === OrderStatus::Disputed && $order->dispute?->isOpen(), 'This order is not in an open dispute.');

        $buyerWins = $outcome === 'refund';
        $order->dispute?->forceFill([
            'status' => $buyerWins ? DisputeStatus::ResolvedBuyer : DisputeStatus::ResolvedSeller,
            'resolution_note' => $note,
            'resolved_by' => $moderator->id,
            'resolved_at' => now(),
        ])->save();

        return $buyerWins
            ? $this->refund($order, $moderator, "Dispute resolved for the buyer: {$note}")
            : $this->release($order, $moderator, "Dispute resolved for the seller: {$note}");
    }

    /** Payouts that failed earlier: try again (run by the payouts:retry command). */
    public function retryFailedPayouts(): int
    {
        $orders = Order::query()
            ->whereIn('status', [OrderStatus::Confirmed, OrderStatus::Disputed])
            ->whereHas('payout', fn ($q) => $q->where('status', PayoutStatus::Failed))
            ->get();

        foreach ($orders as $order) {
            $this->sendPayout($order);
        }

        return $orders->count();
    }

    /* ------------------------------ money moves ------------------------------ */

    private function confirm(Order $order, ?User $actor, string $note): Order
    {
        if ($order->status === OrderStatus::Paid) {
            $order->transitionTo(OrderStatus::HandedOver, $actor, 'Handed over (confirmed directly)');
        }
        $order->transitionTo(OrderStatus::Confirmed, $actor, $note);

        return $this->release($order, $actor, $note);
    }

    /**
     * Split the escrow (fee to Rezlify, the rest owed to the seller) and pay the seller.
     * The order is "released" once the transfer succeeds; a failed transfer is retried later.
     */
    private function release(Order $order, ?User $actor, string $note): Order
    {
        DB::transaction(function () use ($order) {
            if ($order->ledgerEntries()->where('account', 'seller_payable')->exists()) {
                return; // split already recorded (e.g. retrying a payout)
            }
            $this->ledger($order, 'escrow', 'debit', $order->item_amount, 'Released from escrow');
            $this->ledger($order, 'platform_fees', 'credit', $order->fee_amount, 'Rezlify fee');
            if ($order->processor_fee > 0) {
                $this->ledger($order, 'processor_fees', 'credit', $order->processor_fee, 'Paystack charge');
            }
            $this->ledger($order, 'seller_payable', 'credit', $order->seller_amount, 'Owed to seller');
        });

        $this->sendPayout($order, $actor, $note);

        return $order->refresh();
    }

    private function sendPayout(Order $order, ?User $actor = null, ?string $note = null): void
    {
        $order->loadMissing('seller.defaultPayoutAccount');
        $account = $order->seller->defaultPayoutAccount;

        $payout = $order->payout()->first();
        if ($payout?->status === PayoutStatus::Successful) {
            return;
        }
        if (! $account) {
            report(new \RuntimeException("No payout account for seller of {$order->reference}"));

            return;
        }

        $viaPaystack = $order->payments()->where('provider', BuyNowPayments::PROVIDER)->where('status', PaymentStatus::Successful)->exists();

        // An earlier try may have gone through although we never heard: never send again without asking.
        if ($viaPaystack && $payout && str_starts_with((string) $payout->provider_reference, 'rzo-')) {
            $earlier = app(PaystackTransfers::class)->lookup((string) $payout->provider_reference);
            if ($earlier === 'successful') {
                $this->completePayout($order, $payout, (string) $payout->provider_reference, $actor, $note);

                return;
            }
            if ($earlier === 'processing' || $earlier === null) {
                return;
            }
        }

        $payout ??= new Payout(['order_id' => $order->id, 'user_id' => $order->seller_id, 'amount' => $order->seller_amount]);
        // A fresh reference per attempt, so a retried transfer is never mistaken for the failed one.
        $reference = $viaPaystack ? 'rzo-'.strtolower($order->reference).'-'.now()->format('ymdHis') : "{$order->reference}-P".now()->format('ymdHis');

        $payout->forceFill([
            'payout_account_id' => $account->id,
            'status' => PayoutStatus::Processing,
            'provider_reference' => $reference,
            'failure_reason' => null,
        ])->save();

        try {
            $result = $viaPaystack
                ? app(PaystackTransfers::class)->send($account, $order->seller_amount, $reference, "Rezlify {$order->reference}")
                : $this->payments->transfer($account, $order->seller_amount, $reference, "Rezlify {$order->reference}");
        } catch (PaymentUnavailable $e) {
            report($e);
            $payout->forceFill(['status' => PayoutStatus::Failed, 'failure_reason' => 'Payment provider unavailable'])->save();

            return;
        }

        if ($result->failed()) {
            $payout->forceFill(['status' => PayoutStatus::Failed, 'failure_reason' => $result->message])->save();

            return;
        }
        if (! $result->succeeded()) {
            return; // still processing: a notification or the retry command finishes it
        }

        $this->completePayout($order, $payout, $result->providerReference ?? $reference, $actor, $note);
    }

    /** The money reached the seller. Safe to call more than once. */
    public function completePayout(Order $order, Payout $payout, string $providerReference, ?User $actor = null, ?string $note = null): void
    {
        $done = DB::transaction(function () use ($order, $payout, $providerReference, $actor, $note) {
            if (Payout::query()->whereKey($payout->id)->lockForUpdate()->value('status') === PayoutStatus::Successful) {
                return false;
            }
            $payout->forceFill([
                'status' => PayoutStatus::Successful,
                'provider_reference' => $providerReference,
                'sent_at' => now(),
            ])->save();
            $this->ledger($order, 'seller_payable', 'debit', $order->seller_amount, 'Paid out to seller');
            $order->transitionTo(OrderStatus::Released, $actor, $note ?? 'Paid out to seller');

            return true;
        });
        if (! $done) {
            return;
        }

        $naira = '₦'.number_format(intdiv($order->seller_amount, 100));
        Emails::orderCompleted($order);
        $this->note($order, "Order {$order->reference} is complete. {$naira} has been sent to the seller's bank account. Buyer: you can now rate the seller from the order.");
    }

    private function refund(Order $order, User $actor, string $note): Order
    {
        $payment = $order->payments()->where('status', PaymentStatus::Successful)->latest('id')->first();
        $this->require($payment !== null, 'No payment found to refund.');

        $reference = "{$order->reference}-R";
        try {
            if ($payment->provider === BuyNowPayments::PROVIDER) {
                app(Paystack::class)->refund((string) $payment->provider_reference, $order->item_amount);
                $result = new TransferResult('successful', $reference);
            } else {
                $result = $this->payments->refund($payment, $order->item_amount, $reference);
            }
        } catch (PaymentUnavailable $e) {
            report($e);
            throw new HttpException(503, "We couldn't send the refund right now. Please try again shortly.");
        }
        $this->require(! $result->failed(), $result->message ?? 'The refund failed. Please try again.', 502);

        DB::transaction(function () use ($order, $payment, $result, $reference, $actor, $note) {
            $payment->forceFill([
                'refunded_amount' => $order->item_amount,
                'refund_reference' => $result->providerReference ?? $reference,
                'refunded_at' => now(),
            ])->save();

            $this->ledger($order, 'escrow', 'debit', $order->item_amount, 'Refunded to buyer');
            $this->ledger($order, 'refunds', 'credit', $order->item_amount, 'Refund sent');

            $order->transitionTo(OrderStatus::Refunded, $actor, $note);

            // Back on sale (every product of a cart).
            \App\Services\Listings\ProductMarket::lockProducts(array_keys($order->lines()));
            foreach ($order->lines() as $listingId => $quantity) {
                $listing = Listing::query()->whereKey($listingId)->lockForUpdate()->first();
                if ($listing) {
                    $listing->increment('quantity', $quantity);
                    if ($listing->status === ListingStatus::Sold && $listing->sold_via === 'rezlify') {
                        $listing->forceFill(['status' => ListingStatus::Active, 'sold_at' => null, 'sold_via' => null])->save();
                    }
                }
            }
            \App\Services\Listings\ProductMarket::quantitiesChanged(array_keys($order->lines()));
            if ($order->size !== null) {
                \App\Services\Listings\ProductMarket::sizeMoved($order->listing, $order->size, (int) $order->quantity);
            }
        });

        $naira = '₦'.number_format(intdiv($order->item_amount, 100));
        $this->note($order, "Order {$order->reference} was refunded. {$naira} is on its way back to the buyer.");
        Emails::orderRefunded($order, $note);

        return $order->refresh();
    }

    /* -------------------------------- helpers -------------------------------- */

    private function ledger(Order $order, string $account, string $direction, int $amount, string $description): void
    {
        LedgerEntry::create([
            'order_id' => $order->id,
            'account' => $account,
            'direction' => $direction,
            'amount' => $amount,
            'description' => "{$description} ({$order->reference})",
        ]);
    }

    private function require(bool $ok, string $message, int $status = 422): void
    {
        if (! $ok) {
            throw new HttpException($status, $message);
        }
    }

    /** A note in the buyer–seller chat, so both see what happened. Best-effort. */
    private function note(Order $order, string $text): void
    {
        try {
            $conversation = Conversation::firstOrCreate(
                ['listing_id' => $order->listing_id, 'buyer_id' => $order->buyer_id],
                ['seller_id' => $order->seller_id],
            );
            $message = $conversation->messages()->create([
                'sender_id' => $order->buyer_id,
                'type' => MessageType::System,
                'body' => $text,
                'meta' => ['kind' => 'order', 'orderId' => $order->id, 'status' => $order->status->value],
            ]);
            broadcast(new MessageSent($message, $conversation->buyer_id, $conversation->seller_id));
        } catch (\Throwable $e) {
            report($e);
        }
    }
}
