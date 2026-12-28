<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * An order as staff see it: both people, the money split, the dispute and the full history.
 * Never includes the release code.
 *
 * @mixin \App\Models\Order
 */
class AdminOrderResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $person = fn ($u) => [
            'id' => $u->id,
            'name' => $u->name,
            'email' => $u->email,
            'phone' => $u->phone,
            'isVerified' => $u->isVerified(),
        ];

        return [
            'id' => $this->id,
            'reference' => $this->reference,
            'status' => $this->status->value,
            'listing' => [
                'id' => $this->listing->id,
                'slug' => $this->listing->slug,
                'title' => $this->resource->withSize($this->listing->title),
                'photoUrl' => $this->listing->coverPhoto?->url,
            ],
            'buyer' => $person($this->buyer),
            'seller' => $person($this->seller),
            'quantity' => $this->quantity,
            'itemAmount' => $this->item_amount,
            'feeAmount' => $this->fee_amount,
            'sellerAmount' => $this->seller_amount,
            'deliveryMethod' => $this->delivery_method->value,
            'deliveryNote' => $this->delivery_note,
            'dispute' => $this->dispute ? [
                'reason' => $this->dispute->reason->value,
                'reasonLabel' => $this->dispute->reason->label(),
                'description' => $this->dispute->description,
                'status' => $this->dispute->status->value,
                'resolutionNote' => $this->dispute->resolution_note,
                'openedAt' => $this->dispute->created_at->toIso8601String(),
                'resolvedAt' => $this->dispute->resolved_at?->toIso8601String(),
            ] : null,
            'payout' => $this->payout ? [
                'status' => $this->payout->status->value,
                'failureReason' => $this->payout->failure_reason,
                'sentAt' => $this->payout->sent_at?->toIso8601String(),
            ] : null,
            'history' => $this->events->map(fn ($e) => [
                'from' => $e->from_status,
                'to' => $e->to_status,
                'note' => $e->note,
                'by' => $e->actor?->name ?? 'System',
                'at' => $e->created_at?->toIso8601String(),
            ])->values(),
            'paidAt' => $this->paid_at?->toIso8601String(),
            'handedOverAt' => $this->handed_over_at?->toIso8601String(),
            'createdAt' => $this->created_at->toIso8601String(),
            'updatedAt' => $this->updated_at->toIso8601String(),
        ];
    }
}
