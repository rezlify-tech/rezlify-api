<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Support\ReceiptCode;
use Illuminate\Http\JsonResponse;

/**
 * GET /api/receipts/{code}: is this a real Rezlify receipt? Open to anyone who scans the QR or
 * types the code. Shows only what's needed to compare with the paper or screenshot: amount,
 * dates, status, the artisan, and the customer's first name and initial.
 */
class ReceiptVerifyController extends Controller
{
    public function __invoke(string $code): JsonResponse
    {
        $b = ReceiptCode::booking($code);
        if (! $b || $b->paid_at === null) {
            return response()->json(['message' => 'This is not a real Rezlify receipt. Check the code and try again.'], 404);
        }

        $naira = fn (?int $kobo) => $kobo === null ? null : intdiv($kobo, 100);

        return response()->json(['data' => [
            'kind' => 'booking',
            'reference' => $b->reference,
            'status' => $b->status,
            'trade' => $b->tradeName(),
            'artisan' => [
                'name' => $b->shop?->name,
                'slug' => $b->shop?->slug,
                'place' => trim(($b->shop?->city?->name ?? '').', '.($b->shop?->state?->name ?? ''), ', '),
            ],
            'customer' => self::shortName($b->customer?->name),
            'paid' => $naira($b->customerTotal()),
            'refunded' => $naira($b->refunded_amount),
            'paidAt' => $b->paid_at?->toIso8601String(),
            'completedAt' => $b->completed_at?->toIso8601String(),
            'refundedAt' => $b->refunded_at?->toIso8601String(),
            'checkedAt' => now()->toIso8601String(),
        ]]);
    }

    /** "Adaeze Okafor" → "Adaeze O." */
    private static function shortName(?string $name): ?string
    {
        $parts = preg_split('/\s+/', trim((string) $name), -1, PREG_SPLIT_NO_EMPTY);
        if (! $parts) {
            return null;
        }
        $first = array_shift($parts);
        $last = $parts ? mb_strtoupper(mb_substr(end($parts), 0, 1)).'.' : '';

        return trim("{$first} {$last}");
    }
}
