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
        $count = 0;

        SiteOrder::query()
            ->where('payment_status', SiteOrder::PAID)
            ->where('status', SiteOrder::COMPLETED)
            ->whereNotNull('release_at')
            ->where('release_at', '<=', now())
            ->whereDoesntHave('payout', fn ($q) => $q->whereIn('status', [SiteOrderPayout::SUCCESSFUL, SiteOrderPayout::PROCESSING]))
            ->with(['site.shop.user.defaultPayoutAccount', 'payout'])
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
        $owner = $order->site?->shop?->user;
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
            $result = $this->payments->transfer($account, $amount, $reference, "Rezlify website order {$order->code}");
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
}
