<?php

namespace App\Services\Payments;

use App\Models\BookSale;
use App\Models\BookSalePayout;

/** Pays authors for books readers bought, once the waiting time is over. Works like the website order payouts. */
class BookSalePayouts
{
    public function __construct(private PaymentProvider $payments) {}

    /** Authors are paid through Paystack Transfers when SITE_PAYOUT_PROVIDER=paystack, the same switch website orders use. */
    private function viaPaystack(): bool
    {
        return config('rezlify.payments.site_payouts') === 'paystack';
    }

    /** Transfers Paystack was still working on: ask it, and finish them. Runs with every payout run. */
    public function settleProcessing(): void
    {
        if (! $this->viaPaystack()) {
            return;
        }

        BookSalePayout::query()
            ->where('status', BookSalePayout::PROCESSING)
            ->where('updated_at', '<=', now()->subMinutes(2))
            ->limit(200)
            ->get()
            ->each(fn (BookSalePayout $payout) => $this->settleReference((string) $payout->provider_reference));
    }

    /** Ask Paystack how a transfer ended, never trust a notice. Returns the payout's status, or null if unknown. */
    public function settleReference(string $reference): ?string
    {
        $payout = $reference !== '' ? BookSalePayout::query()->where('provider_reference', $reference)->first() : null;
        if (! $payout || $payout->status === BookSalePayout::SUCCESSFUL) {
            return $payout?->status;
        }

        $status = app(PaystackTransfers::class)->status($reference);
        if ($status === 'successful') {
            $payout->forceFill(['status' => BookSalePayout::SUCCESSFUL, 'sent_at' => now(), 'failure_reason' => null])->save();
        } elseif ($status === 'failed') {
            // Failed for good: the next payout run sends it again with a new reference.
            $payout->forceFill(['status' => BookSalePayout::FAILED, 'failure_reason' => 'The bank transfer did not go through'])->save();
        }

        return $status === null ? null : $payout->status;
    }

    /**
     * Pays every sale that is paid, past its waiting time and not refunded. Sales whose transfer failed earlier
     * (no bank account yet, bank down) are tried again. Returns how many sales were attempted.
     */
    public function releaseDue(): int
    {
        $this->settleProcessing();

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
            $result = $this->viaPaystack()
                ? app(PaystackTransfers::class)->send($account, $amount, $reference, 'Rezlify book sale '.$sale->reference)
                : $this->payments->transfer($account, $amount, $reference, 'Rezlify book sale '.$sale->reference);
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
