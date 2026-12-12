<?php

namespace App\Services\Payments;

use App\Models\SiteOrder;
use App\Models\SiteOrderPayout;

/** Pays businesses for website orders that customers paid online and the business has finished. */
class SiteOrderPayouts
{
    public function __construct(private PaymentProvider $payments) {}

    /**
     * Pays every order that is paid, done and past its waiting time. Orders whose transfer failed earlier
     * (no bank account yet, bank down) are tried again. Returns how many orders were attempted.
     */
    public function releaseDue(): int
    {
        $this->settleProcessing();

        $count = 0;

        SiteOrder::query()
            ->where('payment_status', SiteOrder::PAID)
            ->where('status', SiteOrder::COMPLETED)
            ->whereNotNull('release_at')
            ->where('release_at', '<=', now())
            ->whereDoesntHave('payout', fn ($q) => $q->whereIn('status', [SiteOrderPayout::SUCCESSFUL, SiteOrderPayout::PROCESSING]))
            ->with(['site.user.defaultPayoutAccount', 'payout'])
            ->chunkById(100, function ($orders) use (&$count) {
                foreach ($orders as $order) {
                    $this->send($order);
                    $count++;
                }
            });

        return $count;
    }

    public function send(SiteOrder $order): void
    {
        $owner = $order->site?->user;
        $amount = (int) $order->owner_amount;
        $payout = $order->payout;

        if ($payout?->status === SiteOrderPayout::SUCCESSFUL || ! $owner || $amount <= 0) {
            return;
        }

        $payout ??= new SiteOrderPayout(['site_order_id' => $order->id, 'user_id' => $owner->id, 'amount' => $amount]);
        $account = $owner->defaultPayoutAccount;
        if (! $account) {
            // Waits here; once the business adds a bank account the next run pays it.
            $payout->forceFill(['amount' => $amount, 'status' => SiteOrderPayout::FAILED, 'failure_reason' => 'No bank account on file'])->save();

            return;
        }

        // A fresh reference per attempt, so a retry is never mistaken for the failed one.
        $reference = 'rzsp-'.strtolower($order->id).'-'.now()->format('ymdHis');
        $payout->forceFill([
            'payout_account_id' => $account->id,
            'amount' => $amount,
            'status' => SiteOrderPayout::PROCESSING,
            'provider_reference' => $reference,
            'failure_reason' => null,
        ])->save();

        try {
            $result = $this->viaPaystack()
                ? app(PaystackTransfers::class)->send($account, $amount, $reference, "Rezlify website order {$order->code}")
                : $this->payments->transfer($account, $amount, $reference, "Rezlify website order {$order->code}");
        } catch (PaymentUnavailable $e) {
            report($e);
            $payout->forceFill(['status' => SiteOrderPayout::FAILED, 'failure_reason' => 'Payment provider unavailable'])->save();

            return;
        }

        if ($result->failed()) {
            $payout->forceFill(['status' => SiteOrderPayout::FAILED, 'failure_reason' => $result->message])->save();

            return;
        }
        if (! $result->succeeded()) {
            return; // still processing
        }

        $payout->forceFill([
            'status' => SiteOrderPayout::SUCCESSFUL,
            'provider_reference' => $result->providerReference ?? $reference,
            'sent_at' => now(),
        ])->save();
    }

    /** Businesses are paid through Paystack Transfers when SITE_PAYOUT_PROVIDER=paystack. */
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

        SiteOrderPayout::query()
            ->where('status', SiteOrderPayout::PROCESSING)
            ->where('updated_at', '<=', now()->subMinutes(2))
            ->limit(200)
            ->get()
            ->each(fn (SiteOrderPayout $payout) => $this->settleReference((string) $payout->provider_reference));
    }

    /**
     * Paystack says a transfer finished (webhook) or we are checking one: ask Paystack, never trust the notice.
     * Returns the status the payout now has, or null when there is no such payout or Paystack could not be asked.
     */
    public function settleReference(string $reference): ?string
    {
        $payout = $reference !== '' ? SiteOrderPayout::query()->where('provider_reference', $reference)->first() : null;
        if (! $payout || $payout->status === SiteOrderPayout::SUCCESSFUL) {
            return $payout?->status;
        }

        $status = app(PaystackTransfers::class)->status($reference);
        if ($status === 'successful') {
            $payout->forceFill(['status' => SiteOrderPayout::SUCCESSFUL, 'sent_at' => now(), 'failure_reason' => null])->save();
        } elseif ($status === 'failed') {
            // Failed for good: the next payout run sends it again with a new reference.
            $payout->forceFill(['status' => SiteOrderPayout::FAILED, 'failure_reason' => 'The bank transfer did not go through'])->save();
        }

        return $status === null ? null : $payout->status;
    }
}
