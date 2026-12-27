<?php

namespace App\Services\Payments;

use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Enums\PayoutStatus;
use App\Models\LedgerEntry;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Payout;
use App\Services\Orders\OrderService;
use App\Services\Orders\OrderSettlement;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/** Buy now through Paystack. A notice is never trusted on its own: we ask Paystack before counting money. */
class BuyNowPayments
{
    public const PROVIDER = 'paystack';

    public function __construct(private Paystack $paystack) {}

    /** @throws PaymentUnavailable */
    public function open(Order $order, CarbonInterface $expiresAt): void
    {
        $order->loadMissing('buyer');
        $callback = rtrim((string) config('rezlify.web_url'), '/').'/orders/'.$order->id.'?paid=1';

        $started = $this->paystack->initialize($order->reference, $order->item_amount, (string) $order->buyer->email, $callback, [
            'purpose' => 'buy_now',
            'order_id' => $order->id,
        ]);

        $order->payments()->create([
            'provider' => self::PROVIDER,
            'provider_reference' => $order->reference,
            'amount' => $order->item_amount,
            'status' => PaymentStatus::Pending,
            'expires_at' => $expiresAt,
            'payload' => ['pay_url' => $started['url']],
        ]);
    }

    /** Asks Paystack and records money that arrived. Returns what Paystack said ("unknown" if it couldn't be asked). */
    public function sync(Payment $payment): string
    {
        if ($payment->provider !== self::PROVIDER || $payment->status === PaymentStatus::Successful) {
            return 'success';
        }

        $seen = $this->paystack->verify((string) $payment->provider_reference);
        if ($seen['status'] === 'success' && $seen['currency'] === 'NGN') {
            $order = app(OrderService::class)->markPaid($payment, new IncomingPayment((string) $payment->provider_reference, (int) $seen['amount']));
            // Paid after the order was cancelled or ran out of time: the money goes straight back.
            if ($order->fresh()->status === OrderStatus::Cancelled) {
                $this->refundLate($payment->fresh());
            }
        }

        return $seen['status'];
    }

    public function refundLate(Payment $payment): void
    {
        if ($payment->status !== PaymentStatus::Successful || $payment->refunded_at || $payment->order->status !== OrderStatus::Cancelled) {
            return;
        }

        try {
            $this->paystack->refund((string) $payment->provider_reference, $payment->amount);
        } catch (PaymentUnavailable $e) {
            report($e);

            return; // payouts:retry tries again
        }

        DB::transaction(function () use ($payment) {
            $locked = Payment::query()->whereKey($payment->id)->lockForUpdate()->firstOrFail();
            if ($locked->refunded_at) {
                return;
            }
            $locked->forceFill(['refunded_amount' => $locked->amount, 'refund_reference' => $locked->provider_reference.'-R', 'refunded_at' => now()])->save();
            foreach ([['escrow', 'debit'], ['refunds', 'credit']] as [$account, $direction]) {
                LedgerEntry::create(['order_id' => $locked->order_id, 'account' => $account, 'direction' => $direction, 'amount' => $locked->amount, 'description' => "Late payment sent back ({$locked->provider_reference})"]);
            }
        });
    }

    /** Refunds and transfers still hanging. Runs with payouts:retry. */
    public function tidy(): void
    {
        Payment::query()->where('provider', self::PROVIDER)->where('status', PaymentStatus::Successful)->whereNull('refunded_at')
            ->whereHas('order', fn ($q) => $q->where('status', OrderStatus::Cancelled))
            ->with('order')->limit(100)->get()->each(fn (Payment $p) => $this->refundLate($p));

        Payout::query()->where('status', PayoutStatus::Processing)->where('provider_reference', 'like', 'rzo-%')
            ->where('updated_at', '<=', now()->subMinutes(2))->limit(100)->get()
            ->each(fn (Payout $p) => $this->settlePayout((string) $p->provider_reference));
    }

    /** Paystack says a transfer to a seller finished, or we are checking one: ask Paystack. */
    public function settlePayout(string $reference): void
    {
        $payout = str_starts_with($reference, 'rzo-') ? Payout::query()->where('provider_reference', $reference)->first() : null;
        if (! $payout || $payout->status === PayoutStatus::Successful) {
            return;
        }

        $status = app(PaystackTransfers::class)->lookup($reference);
        if ($status === 'successful') {
            app(OrderSettlement::class)->completePayout($payout->order, $payout, $reference);
        } elseif ($status === 'failed') {
            $payout->forceFill(['status' => PayoutStatus::Failed, 'failure_reason' => 'The bank transfer did not go through'])->save();
        }
    }
}
