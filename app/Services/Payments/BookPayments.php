<?php

namespace App\Services\Payments;

use App\Models\SermonBook;
use App\Models\SermonBookPurchase;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Pays to publish a sermon book (once, at the price set in the admin panel) through Paystack's hosted checkout. As with website orders and
 * gallery packs, a notice is never trusted on its own: we ask Paystack before publishing, and only once.
 */
class BookPayments
{
    public function __construct(private Paystack $paystack) {}

    /**
     * Records the purchase and starts the payment. The person is sent to the returned address to pay.
     *
     * @return array{purchase: SermonBookPurchase, url: string}
     *
     * @throws PaymentUnavailable
     */
    public function start(User $user, SermonBook $book): array
    {
        $purchase = SermonBookPurchase::create([
            'user_id' => $user->id,
            'sermon_book_id' => $book->id,
            'amount' => SermonBook::priceNaira() * 100,
            'reference' => 'BK-'.Str::upper(Str::random(12)),
            'status' => SermonBookPurchase::PENDING,
        ]);

        $callback = rtrim((string) config('rezlify.web_url'), '/').'/account/website/books/'.$book->id.'?paid='.$purchase->reference;

        try {
            $started = $this->paystack->initialize($purchase->reference, $purchase->amount, (string) $user->email, $callback, [
                'purpose' => 'sermon_book',
                'book_id' => $book->id,
            ]);
        } catch (PaymentUnavailable $e) {
            $purchase->delete();

            throw $e;
        }

        return ['purchase' => $purchase, 'url' => $started['url']];
    }

    /** Asks Paystack about a purchase still waiting and publishes the book if the money arrived. Safe to call any number of times. */
    public function sync(SermonBookPurchase $purchase): SermonBookPurchase
    {
        if ($purchase->status !== SermonBookPurchase::PENDING) {
            return $purchase;
        }

        $seen = $this->paystack->verify($purchase->reference);
        if ($seen['status'] === 'success' && $seen['currency'] === 'NGN' && $seen['amount'] >= $purchase->amount) {
            $this->settle($purchase, (int) ($seen['fees'] ?? 0));
        }

        return $purchase->fresh();
    }

    /** Marks it paid and publishes the book, exactly once. */
    public function settle(SermonBookPurchase $purchase, int $fees = 0): void
    {
        DB::transaction(function () use ($purchase, $fees) {
            $locked = SermonBookPurchase::whereKey($purchase->id)->lockForUpdate()->first();
            if (! $locked || $locked->status === SermonBookPurchase::PAID) {
                return;
            }

            $now = now();
            $locked->forceFill(['status' => SermonBookPurchase::PAID, 'paid_at' => $now, 'fees' => $fees])->save();

            $book = $locked->sermon_book_id ? SermonBook::whereKey($locked->sermon_book_id)->lockForUpdate()->first() : null;
            if ($book && $book->paid_at === null) {
                $book->paid_at = $now;
                $book->save();
            }
        });
    }
}
