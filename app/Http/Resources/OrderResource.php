<?php

namespace App\Http\Resources;

use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * An order from the signed-in person's side. Buyers see how to pay; sellers see their fee and payout.
 * Load with: listing.coverPhoto, buyer, seller, payments, payout, dispute, review (a cart's items load themselves).
 *
 * @mixin \App\Models\Order
 */
class OrderResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $me = $request->user();
        $isSeller = $me && $this->seller_id === $me->id;
        $payment = $this->payments->sortByDesc('id')->first();
        $other = $isSeller ? $this->buyer : $this->seller;
        $status = $this->status;
        $beforeConfirm = in_array($status, [OrderStatus::Paid, OrderStatus::HandedOver], true);

        return [
            'id' => $this->id,
            'reference' => $this->reference,
            'role' => $isSeller ? 'selling' : 'buying',
            'status' => $this->status->value,
            'listing' => [
                'id' => $this->listing->id,
                'slug' => $this->listing->slug,
                'title' => $this->withSize($this->listing->title),
                'photoUrl' => $this->listing->coverPhoto?->url,
            ],
            'otherUser' => [
                'id' => $other->id,
                'name' => $other->name,
                'avatarUrl' => $other->avatar_url,
                'isVerified' => $other->isVerified(),
            ],
            'quantity' => $this->quantity,
            // A cart order: every product (the listing above is the first one).
            'itemCount' => (int) ($this->item_count ?? 1),
            'items' => $this->isCart() ? $this->cartItems() : null,
            'itemAmount' => $this->item_amount,
            // Only the seller sees the fee and what they'll receive.
            'feeAmount' => $this->when($isSeller, $this->fee_amount),
            'sellerAmount' => $this->when($isSeller, $this->seller_amount),
            'processorFee' => $this->when($isSeller, (int) $this->processor_fee),
            'deliveryMethod' => $this->delivery_method->value,
            'deliveryNote' => $this->delivery_note,
            // How to pay: only for the buyer, only while unpaid.
            'payment' => ! $isSeller && $this->status === OrderStatus::PendingPayment && $payment?->status === PaymentStatus::Pending ? [
                'method' => $payment->provider === 'paystack' ? 'paystack' : 'transfer',
                'payUrl' => $payment->provider === 'paystack' ? ($payment->payload['pay_url'] ?? null) : null,
                'accountNumber' => $payment->virtual_account_number,
                'bankName' => $payment->virtual_account_bank,
                'accountName' => $payment->payload['account_name'] ?? null,
                'amount' => $payment->amount,
                'expiresAt' => $payment->expires_at?->toIso8601String(),
            ] : null,
            // The buyer shows this to the seller at a meetup; the seller enters it to get paid.
            'releaseCode' => ! $isSeller && $beforeConfirm ? $this->release_code : null,
            // What the signed-in person can do right now. The website shows buttons from this.
            'actions' => [
                'pay' => ! $isSeller && $status === OrderStatus::PendingPayment,
                'cancel' => ! $isSeller && $status === OrderStatus::PendingPayment,
                'handOver' => $isSeller && $status === OrderStatus::Paid,
                'enterCode' => $isSeller && $beforeConfirm,
                'refund' => $isSeller && $status === OrderStatus::Paid,
                'confirm' => ! $isSeller && $beforeConfirm,
                'dispute' => ! $isSeller && $beforeConfirm,
                // Rate the seller once it's complete; the buyer can change it for 7 days.
                'review' => ! $isSeller && $status === OrderStatus::Released
                    && (! $this->review || $this->review->created_at->gt(now()->subDays(7))),
                'replyToReview' => $isSeller && $this->review && $this->review->seller_reply === null,
                'receipt' => $this->paid_at !== null,
            ],
            'review' => $this->review ? [
                'id' => $this->review->id,
                'rating' => $this->review->rating,
                'comment' => $this->review->comment,
                'reply' => $this->review->seller_reply,
                'createdAt' => $this->review->created_at->toIso8601String(),
            ] : null,
            'dispute' => $this->dispute ? [
                'reason' => $this->dispute->reason->value,
                'reasonLabel' => $this->dispute->reason->label(),
                'description' => $this->dispute->description,
                'status' => $this->dispute->status->value,
                'resolutionNote' => $this->dispute->resolution_note,
                'openedAt' => $this->dispute->created_at->toIso8601String(),
                'resolvedAt' => $this->dispute->resolved_at?->toIso8601String(),
            ] : null,
            // Only the seller sees how their payout is going.
            'payout' => $isSeller && $this->payout ? [
                'status' => $this->payout->status->value,
                'sentAt' => $this->payout->sent_at?->toIso8601String(),
            ] : null,
            'paidAt' => $this->paid_at?->toIso8601String(),
            'handedOverAt' => $this->handed_over_at?->toIso8601String(),
            'autoReleaseAt' => $this->auto_release_at?->toIso8601String(),
            'confirmedAt' => $this->confirmed_at?->toIso8601String(),
            'releasedAt' => $this->released_at?->toIso8601String(),
            'refundedAt' => $this->refunded_at?->toIso8601String(),
            'cancelledAt' => $this->cancelled_at?->toIso8601String(),
            'createdAt' => $this->created_at->toIso8601String(),
        ];
    }

    /** A cart order's products, with the price each was bought at. */
    private function cartItems(): array
    {
        $items = $this->relationLoaded('items') ? $this->items : $this->items()->get();
        $items->loadMissing('listing.coverPhoto');

        return $items->map(fn ($i) => [
            'listingId' => $i->listing_id,
            'slug' => $i->listing?->slug,
            'title' => $i->title,
            'photoUrl' => $i->listing?->coverPhoto?->url,
            'quantity' => $i->quantity,
            'unitPrice' => $i->unit_price,
            'amount' => $i->unit_price * $i->quantity,
        ])->values()->all();
    }
}
