<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\SermonBook;
use App\Models\SermonBookPurchase;
use App\Services\Payments\BookPayments;
use App\Services\Payments\PaymentUnavailable;
use App\Services\Payments\Paystack;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Publishing a sermon book: pay on Paystack, then confirm it on the way back. */
class SermonBookPaymentController extends Controller
{
    /** POST /api/me/books/{id}/publish: starts the payment; the person goes to the returned url to pay. */
    public function buy(Request $request, int $id, BookPayments $payments): JsonResponse
    {
        $book = SermonBook::where('user_id', $request->user()->id)->whereKey($id)->firstOrFail();

        if ($book->paid_at !== null) {
            return response()->json(['message' => 'This book is already published.'], 422);
        }
        if ($book->words() < 1) {
            return response()->json(['message' => 'Add your sermon text before publishing.', 'errors' => ['book' => ['Add your sermon text before publishing.']]], 422);
        }
        if (! Paystack::enabled()) {
            return response()->json(['message' => 'Online payments are not switched on yet. Please try again later.'], 503);
        }

        try {
            $started = $payments->start($request->user(), $book);
        } catch (PaymentUnavailable $e) {
            report($e);

            return response()->json(['message' => 'We could not reach the payment service. Please try again in a moment.'], 503);
        }

        return response()->json(['data' => ['url' => $started['url'], 'reference' => $started['purchase']->reference]], 201);
    }

    /** POST /api/me/books/payments/{reference}/check: the person is back from paying; confirm it with Paystack. */
    public function check(Request $request, string $reference, BookPayments $payments): JsonResponse
    {
        $purchase = SermonBookPurchase::where('user_id', $request->user()->id)->where('reference', $reference)->firstOrFail();
        $purchase = $payments->sync($purchase);

        return response()->json(['data' => [
            'status' => $purchase->status,
            'paid' => $purchase->status === SermonBookPurchase::PAID,
            'book' => $purchase->book?->present(),
        ]]);
    }
}
