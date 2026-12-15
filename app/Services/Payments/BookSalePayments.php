<?php

namespace App\Services\Payments;

use App\Models\BookSale;
use App\Models\SermonBook;
use Illuminate\Support\Str;

/**
 * A reader buying a published book through Paystack's hosted checkout. As with every other payment here, a notice
 * is never trusted on its own: we ask Paystack before counting the money, and only once.
 */
class BookSalePayments
{
    public function __construct(private Paystack $paystack) {}

    /**
     * Records the sale and starts the payment. The reader is sent to the returned address to pay.
     *
     * @return array{sale: BookSale, url: string}
     *
     * @throws PaymentUnavailable
     */
    public function start(SermonBook $book, string $name, string $email, ?\App\Models\BookDiscountCode $code = null): array
    {
        $sale = new BookSale([
            'sermon_book_id' => $book->id,
            'user_id' => $book->user_id,
            'buyer_name' => $name !== '' ? $name : null,
            'buyer_email' => $email,
            'reference' => 'BS-'.Str::upper(Str::random(12)),
            'amount' => $code ? ($code->discount((int) $book->sale_price)['final'] ?? (int) $book->sale_price * 100) : (int) $book->sale_price * 100,
            'status' => BookSale::PENDING,
        ]);
        $sale->forceFill(['download_token' => Str::lower(Str::random(32)), 'discount_code_id' => $code?->id, 'discount_amount' => $code ? (int) $book->sale_price * 100 - $sale->amount : 0])->save();

        $callback = rtrim((string) config('rezlify.web_url'), '/').'/buy/'.$book->share_token.'?paid='.$sale->reference;

        try {
            $started = $this->paystack->initialize($sale->reference, $sale->amount, $email, $callback, [
                'purpose' => 'book_sale',
                'book_id' => $book->id,
            ]);
        } catch (PaymentUnavailable $e) {
            $sale->delete();

            throw $e;
        }

        return ['sale' => $sale, 'url' => $started['url']];
    }

    /** Asks Paystack about a sale still waiting and counts it if the money arrived. Safe to call any number of times. */
    public function sync(BookSale $sale): BookSale
    {
        if ($sale->status !== BookSale::PENDING) {
            return $sale;
        }

        $seen = $this->paystack->verify($sale->reference);
        if ($seen['status'] === 'success' && $seen['currency'] === 'NGN' && $seen['amount'] >= $sale->amount) {
            if ($sale->markPaid((int) $seen['amount'], (int) ($seen['fees'] ?? 0))) {
                \App\Support\Emails::bookSalePaid($sale->fresh());
            }
        }

        return $sale->fresh();
    }
}
