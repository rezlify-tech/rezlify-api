<?php

namespace App\Services\Payments;

use App\Models\BookSale;
use App\Models\BookSalePayout;

/** Pays authors for books readers bought, once the waiting time is over. Works like the website order payouts. */
class BookSalePayouts
{
    public function __construct(private PaymentProvider $payments) {}

    /**
     * Pays every sale that is paid, past its waiting time and not refunded. Sales whose transfer failed earlier
     * (no bank account yet, bank down) are tried again. Returns how many sales were attempted.
     */
    public function releaseDue(): int
    {
        $count = 0;

        BookSale::query()
            ->where('status', BookSale::PAID)
            ->whereNull('refunded_at')
            ->whereNotNull('release_at')
            ->where('release_at', '<=', now())
            ->whereDoesntHave('payout', fn ($q) => $q->whereIn('status', [BookSalePayout::SUCCESSFUL, BookSalePayout::PROCESSING]))
            ->with(['author.defaultPayoutAccount', 'payout', 'book'])
            ->chunkById(100, function ($sales) use (&$count) {
                foreach ($sales as $sale) {
                    $this->send($sale);
                    $count++;
                }
            });

        return $count;
    }

    public function send(BookSale $sale): void
    {
        $author = $sale->author;
        $amount = (int) $sale->author_amount;
        $payout = $sale->payout;

        if ($payout?->status === BookSalePayout::SUCCESSFUL || ! $author || $amount <= 0) {
            return;
        }

        $payout ??= new BookSalePayout(['book_sale_id' => $sale->id, 'user_id' => $author->id, 'amount' => $amount]);
        $account = $author->defaultPayoutAccount;
        if (! $account) {
            // Waits here; once the author adds a verified bank account the next run pays it.
            $payout->forceFill(['amount' => $amount, 'status' => BookSalePayout::FAILED, 'failure_reason' => 'No bank account on file'])->save();

            return;
        }

        // A fresh reference per attempt, so a retry is never mistaken for the failed one.
        $reference = 'rzbk-'.$sale->id.'-'.now()->format('ymdHis');
        $payout->forceFill([
            'payout_account_id' => $account->id,
            'amount' => $amount,
            'status' => BookSalePayout::PROCESSING,
            'provider_reference' => $reference,
            'failure_reason' => null,
        ])->save();

        try {
            $result = $this->payments->transfer($account, $amount, $reference, 'Rezlify book sale '.$sale->reference);
        } catch (PaymentUnavailable $e) {
            report($e);
            $payout->forceFill(['status' => BookSalePayout::FAILED, 'failure_reason' => 'Payment provider unavailable'])->save();

            return;
        }

        if ($result->failed()) {
            $payout->forceFill(['status' => BookSalePayout::FAILED, 'failure_reason' => $result->message])->save();

            return;
        }
        if (! $result->succeeded()) {
            return; // still processing
        }

        $payout->forceFill([
            'status' => BookSalePayout::SUCCESSFUL,
            'provider_reference' => $result->providerReference ?? $reference,
            'sent_at' => now(),
        ])->save();
    }
}
