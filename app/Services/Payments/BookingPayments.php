<?php

namespace App\Services\Payments;

use App\Models\Booking;
use App\Models\BookingPayment;
use App\Models\BookingPayout;
use App\Models\LedgerEntry;
use App\Services\Bookings\BookingMoney;
use Illuminate\Support\Facades\DB;

/** Bookings through Paystack. A notice is never trusted on its own: we ask Paystack before counting money. */
class BookingPayments
{
    public const PROVIDER = 'paystack';

    public function __construct(private Paystack $paystack) {}

    /** @throws PaymentUnavailable */
    public function open(Booking $booking): BookingPayment
    {
        $booking->loadMissing('customer');
        // A new reference each time: a booking may be paid for on a second or third try.
        $reference = $booking->reference.'-'.now()->format('ymdHis').random_int(10, 99);
        $callback = rtrim((string) config('rezlify.web_url'), '/').'/account/bookings?tab=mine&booking='.$booking->id;

        $started = $this->paystack->initialize($reference, $booking->customerTotal(), (string) $booking->customer->email, $callback, [
            'purpose' => 'booking',
            'booking_id' => $booking->id,
        ]);

        return $booking->payments()->create([
            'provider' => self::PROVIDER,
            'provider_reference' => $reference,
            'amount' => $booking->customerTotal(),
            'status' => BookingPayment::PENDING,
            'expires_at' => now()->addMinutes((int) \App\Support\AppSettings::get('payment_expires_minutes')),
            'payload' => ['pay_url' => $started['url']],
        ]);
    }

    /** Asks Paystack and records money that arrived, for the current quote or for an old one. */
    public function sync(BookingPayment $payment): void
    {
        if ($payment->provider !== self::PROVIDER || $payment->status === BookingPayment::SUCCESSFUL) {
            return;
        }

        $seen = $this->paystack->verify((string) $payment->provider_reference);
        if ($seen['status'] !== 'success' || $seen['currency'] !== 'NGN') {
            return;
        }

        $amount = (int) $seen['amount'];
        $booking = $payment->booking()->firstOrFail();
        // Only the quote as it stands now can be paid: same price, and its terms still agreed.
        $current = $booking->status === Booking::QUOTED
            && $payment->amount === $booking->customerTotal() && $amount >= $payment->amount
            && (! $booking->terms || $booking->terms_accepted_at !== null);

        if ($current) {
            app(BookingMoney::class)->markPaid($payment, new IncomingPayment((string) $payment->provider_reference, $amount));
            // Something changed while we were asking: markPaid flagged it, so send it back.
            $this->refundStale($payment->fresh());

            return;
        }

        $this->keepForRefund($payment, $amount);
    }

    /** Money for a quote that was replaced, cancelled or already paid: record it and send it back. */
    private function keepForRefund(BookingPayment $payment, int $amount): void
    {
        DB::transaction(function () use ($payment, $amount) {
            $locked = BookingPayment::query()->whereKey($payment->id)->lockForUpdate()->firstOrFail();
            if ($locked->status === BookingPayment::SUCCESSFUL) {
                return;
            }
            $locked->forceFill(['status' => BookingPayment::SUCCESSFUL, 'paid_at' => now(), 'amount' => $amount, 'payload' => ($locked->payload ?? []) + ['stale' => true]])->save();
            $this->ledger($locked, 'escrow', 'credit', 'Payment for an old quote');
        });

        $this->refundStale($payment->fresh());
    }

    private function refundStale(BookingPayment $payment): void
    {
        if (! ($payment->payload['stale'] ?? false) || $payment->refund_reference) {
            return;
        }

        try {
            $this->paystack->refund((string) $payment->provider_reference, (int) $payment->amount);
        } catch (PaymentUnavailable $e) {
            report($e);

            return; // tried again by bookings:release-due
        }

        DB::transaction(function () use ($payment) {
            $locked = BookingPayment::query()->whereKey($payment->id)->lockForUpdate()->firstOrFail();
            if ($locked->refund_reference) {
                return;
            }
            $locked->forceFill(['refund_reference' => $locked->provider_reference.'-R'])->save();
            $this->ledger($locked, 'escrow', 'debit', 'Sent back: old quote');
            $this->ledger($locked, 'refunds', 'credit', 'Sent back: old quote');
        });
    }

    private function ledger(BookingPayment $payment, string $account, string $direction, string $description): void
    {
        LedgerEntry::create([
            'booking_id' => $payment->booking_id,
            'account' => $account,
            'direction' => $direction,
            'amount' => $payment->amount,
            'description' => "{$description} ({$payment->provider_reference})",
        ]);
    }

    /** Missed notices, refunds and transfers still hanging. Runs with bookings:release-due. */
    public function tidy(): void
    {
        BookingPayment::query()->where('provider', self::PROVIDER)->where('status', '!=', BookingPayment::SUCCESSFUL)
            ->where('created_at', '>=', now()->subDay())->where('created_at', '<=', now()->subMinutes(3))
            ->latest('id')->limit(100)->get()->each(fn (BookingPayment $p) => $this->sync($p));

        BookingPayment::query()->where('provider', self::PROVIDER)->whereNotNull('payload->stale')->whereNull('refund_reference')
            ->limit(100)->get()->each(fn (BookingPayment $p) => $this->refundStale($p));

        BookingPayout::query()->where('status', BookingPayout::PROCESSING)->where('provider_reference', 'like', 'rzb-%')
            ->where('updated_at', '<=', now()->subMinutes(2))->limit(100)->get()
            ->each(fn (BookingPayout $p) => $this->settlePayout((string) $p->provider_reference));
    }

    /** Paystack says a transfer to an artisan finished, or we are checking one. */
    public function settlePayout(string $reference): void
    {
        $payout = str_starts_with($reference, 'rzb-') ? BookingPayout::query()->where('provider_reference', $reference)->first() : null;
        if (! $payout || $payout->status === BookingPayout::SUCCESSFUL) {
            return;
        }

        $status = app(PaystackTransfers::class)->lookup($reference);
        if ($status === 'successful') {
            app(BookingMoney::class)->completePayout(Booking::findOrFail($payout->booking_id), $payout, $reference);
        } elseif ($status === 'failed' || ($status === 'not_found' && $payout->updated_at?->lte(now()->subMinutes(30)))) {
            // Failed, or never reached Paystack at all: bookings:release-due sends it again.
            $payout->forceFill(['status' => BookingPayout::FAILED, 'failure_reason' => 'The bank transfer did not go through'])->save();
        }
    }
}
