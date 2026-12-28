<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Booking;
use App\Models\Order;
use App\Support\OrderReceipt;
use App\Support\ReceiptCode;
use Illuminate\Http\JsonResponse;

/**
 * GET /api/receipts/{code}: is this a real Rezlify receipt? Open to anyone who scans the QR or
 * types the code. Shows only what's needed to compare with the paper or screenshot: amount,
 * dates, status, who was paid, and the payer's first name and initial.
 */
class ReceiptVerifyController extends Controller
{
    public function __invoke(string $code): JsonResponse
    {
        $found = ReceiptCode::find($code);
        if (! $found || $found->paid_at === null) {
            return response()->json(['message' => 'This is not a real Rezlify receipt. Check the code and try again.'], 404);
        }

        $data = $found instanceof Booking ? $this->booking($found) : $this->order($found);

        return response()->json(['data' => $data + ['checkedAt' => now()->toIso8601String()]]);
    }

    private function booking(Booking $b): array
    {
        $naira = fn (?int $kobo) => $kobo === null ? null : intdiv($kobo, 100);

        return [
            'kind' => 'booking',
            'reference' => $b->reference,
            'status' => $b->status,
            'trade' => $b->tradeName(),
            'artisan' => [
                'name' => $b->shop?->name,
                'slug' => $b->shop?->slug,
                'place' => trim(($b->shop?->city?->name ?? '').', '.($b->shop?->state?->name ?? ''), ', '),
            ],
            'customer' => OrderReceipt::shortName($b->customer?->name),
            'paid' => $naira($b->customerTotal()),
            'refunded' => $naira($b->refunded_amount),
            'paidAt' => $b->paid_at?->toIso8601String(),
            'completedAt' => $b->completed_at?->toIso8601String(),
            'refundedAt' => $b->refunded_at?->toIso8601String(),
        ];
    }

    private function order(Order $o): array
    {
        return [
            'kind' => 'order',
            'reference' => $o->reference,
            'status' => $o->status->value,
            'item' => $o->withSize($o->listing?->title),
            'quantity' => $o->quantity,
            'seller' => [
                'name' => OrderReceipt::sellerName($o),
                'shopSlug' => OrderReceipt::shopSlug($o),
                'place' => OrderReceipt::place($o),
            ],
            'buyer' => OrderReceipt::shortName($o->buyer?->name),
            'paid' => intdiv($o->item_amount, 100),
            'refunded' => OrderReceipt::refunded($o),
            'paidAt' => $o->paid_at?->toIso8601String(),
            'completedAt' => ($o->released_at ?? $o->confirmed_at)?->toIso8601String(),
            'refundedAt' => $o->refunded_at?->toIso8601String(),
        ];
    }
}
