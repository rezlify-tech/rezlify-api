<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\BookSale;
use App\Models\SermonBook;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/** The author's side of selling a published book: the price, and what has sold. */
class SermonBookSaleController extends Controller
{
    /** PUT /api/me/books/{id}/sale {price: whole naira, or null to stop selling} */
    public function price(Request $request, int $id): JsonResponse
    {
        $book = SermonBook::where('user_id', $request->user()->id)->whereKey($id)->firstOrFail();
        if ($book->paid_at === null) {
            return response()->json(['message' => 'Publish this book to sell it.'], 402);
        }

        $data = $request->validate(['price' => ['present', 'nullable', 'integer', 'min:100', 'max:1000000']], [
            'price.min' => 'The smallest price is ₦100.',
            'price.max' => 'The biggest price is ₦1,000,000.',
        ]);

        $book->sale_price = $data['price'];
        if ($data['price'] !== null && ! $book->share_token) {
            $book->share_token = $this->freshToken();
        }
        $book->save();

        return response()->json(['data' => $this->summary($book)]);
    }

    /** GET /api/me/books/{id}/sale: the price, the buying link, and the sales so far. */
    public function show(Request $request, int $id): JsonResponse
    {
        $book = SermonBook::where('user_id', $request->user()->id)->whereKey($id)->firstOrFail();

        return response()->json(['data' => $this->summary($book)]);
    }

    private function summary(SermonBook $book): array
    {
        $paid = BookSale::where('sermon_book_id', $book->id)->where('status', BookSale::PAID);

        return [
            'price' => $book->sale_price,
            'buy_path' => $book->sale_price !== null && $book->share_token ? '/buy/'.$book->share_token : null,
            'sold' => (clone $paid)->count(),
            'earned' => (int) (clone $paid)->sum('author_amount'),
            'recent' => (clone $paid)->latest('paid_at')->limit(10)->get()->map(fn (BookSale $s) => [
                'paid_at' => $s->paid_at?->toIso8601String(),
                'buyer' => Str::mask((string) $s->buyer_email, '*', 2, max(1, strpos((string) $s->buyer_email, '@') - 2)),
                'author_amount' => $s->author_amount,
            ])->all(),
        ];
    }

    private function freshToken(): string
    {
        do {
            $token = Str::lower(Str::random(10));
        } while (SermonBook::where('share_token', $token)->exists());

        return $token;
    }
}
