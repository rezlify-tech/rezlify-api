<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\BookSale;
use App\Models\SermonBook;
use App\Services\Payments\BookSalePayments;
use App\Services\Payments\PaymentUnavailable;
use App\Services\Payments\Paystack;
use App\Support\BookPdf;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/** A reader buying a book from its author: see the offer, pay on Paystack, confirm on the way back, download. */
class BookSalePublicController extends Controller
{
    /** GET /api/public/books/{token}/sale: what the buying page shows. */
    public function offer(string $token): JsonResponse
    {
        $book = $this->forSale($token);

        return response()->json(['data' => [
            'title' => $book->title,
            'subtitle' => $book->subtitle,
            'author' => $book->author,
            'price' => $book->sale_price,
            'has_cover' => $book->imagePath('coverprint') !== null,
            'has_codes' => \App\Models\BookDiscountCode::where('sermon_book_id', $book->id)->where('active', true)->exists(),
            'offer' => BookDiscountController::offerFor($book),
            ...\App\Support\BookRating::of($book->id),
        ]]);
    }

    /** GET /api/public/books/{token}/sale-cover: the finished front cover, for the buying page. */
    public function cover(string $token)
    {
        $path = $this->forSale($token)->imagePath('coverprint');
        abort_unless($path, 404, 'No cover.');

        return Storage::disk('local')->response($path, null, ['Cache-Control' => 'public, max-age=300']);
    }

    /** POST /api/public/books/{token}/buy {name?, email}: starts the payment; the reader goes to the returned url. */
    public function buy(Request $request, string $token, BookSalePayments $payments): JsonResponse
    {
        $book = $this->forSale($token);
        $data = $request->validate([
            'name' => ['nullable', 'string', 'max:120'],
            'email' => ['required', 'email:rfc', 'max:190'],
            'code' => ['nullable', 'string', 'max:40'],
        ]);

        if (! Paystack::enabled()) {
            return response()->json(['message' => 'Online payments are not switched on yet. Please try again later.'], 503);
        }

        try {
            $code = filled($data['code'] ?? null) ? BookDiscountController::lookup($book, (string) $data['code']) : null;
            if (filled($data['code'] ?? null) && (! $code || ! $code->discount((int) $book->sale_price))) {
                return response()->json(['message' => 'That code is not valid.'], 422);
            }
            $started = $payments->start($book, trim((string) ($data['name'] ?? '')), Str::lower($data['email']), $code);
        } catch (PaymentUnavailable $e) {
            report($e);

            return response()->json(['message' => 'We could not reach the payment service. Please try again in a moment.'], 503);
        }

        return response()->json(['data' => ['url' => $started['url'], 'reference' => $started['sale']->reference]], 201);
    }

    /** POST /api/public/book-sales/{reference}/check: the reader is back from paying; confirm it with Paystack. */
    public function check(string $reference, BookSalePayments $payments): JsonResponse
    {
        $sale = $payments->sync(BookSale::where('reference', $reference)->firstOrFail());
        $paid = $sale->status === BookSale::PAID && $sale->refunded_at === null;

        return response()->json(['data' => [
            'status' => $sale->status,
            'paid' => $paid,
            'title' => $sale->book?->title,
            'download_path' => $paid ? "/api/public/book-sales/{$sale->reference}/{$sale->download_token}/pdf" : null,
        ]]);
    }

    /** GET /api/public/book-sales/{reference}/{download}/pdf: the book, for a reader who paid. The secret in the address is the key. */
    public function pdf(string $reference, string $download)
    {
        $sale = BookSale::where('reference', $reference)->where('status', BookSale::PAID)->whereNull('refunded_at')->firstOrFail();
        abort_unless($sale->download_token && hash_equals($sale->download_token, $download), 404);

        $book = $sale->book ?? abort(404);
        try {
            $path = BookPdf::make($book);
        } catch (\RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 503);
        }

        return Storage::disk('local')->download($path, (Str::slug($book->title) ?: 'book').'.pdf', ['Content-Type' => 'application/pdf']);
    }

    /** A published book with a price, found by its link. Anything else is a plain 404. */
    private function forSale(string $token): SermonBook
    {
        return SermonBook::where('share_token', $token)->whereNotNull('paid_at')->whereNotNull('sale_price')->firstOrFail();
    }
}
