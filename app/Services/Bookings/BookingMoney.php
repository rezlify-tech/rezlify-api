<?php

namespace App\Services\Bookings;

use App\Models\Booking;
use App\Models\BookingDispute;
use App\Models\BookingPayment;
use App\Models\BookingPayout;
use App\Models\LedgerEntry;
use App\Models\User;
use App\Services\Artisans\Rankings;
use App\Services\Payments\IncomingPayment;
use App\Services\Payments\BookingPayments;
use App\Services\Payments\PaymentProvider;
use App\Services\Payments\Paystack;
use App\Services\Payments\PaystackTransfers;
use App\Services\Payments\TransferResult;
use App\Support\BookingPay;
use App\Services\Payments\PaymentUnavailable;
use App\Support\AppSettings;
use App\Support\Emails;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * The money side of booking an artisan. All amounts in kobo.
 *
 *   invoice   artisan sends line items (accepted or quoted, unpaid; sending again replaces it)
 *   pay       customer gets a one-time account for the total (price + payment charge)
 *   paid      money arrives: held in escrow, the artisan can start
 *   done      artisan: "job done" → the customer has booking_release_hours to report a problem
 *   confirm   customer happy (or the time runs out) → artisan paid (price − Rezlify fee)
 *   dispute   customer reports a problem first → held until staff decide (refund, release or split)
 *   refund    artisan can't do the job → the customer gets the price back (the payment charge isn't refundable)
 *
 * Ledger accounts: escrow, platform_fees, payment_charges, artisan_payable, refunds.
 */
class BookingMoney
{
    public function __construct(private PaymentProvider $payments, private Rankings $rankings) {}

    /**
     * @param  list<array{label: string, amount: int}>  $items  amounts in kobo
     */
    public function sendInvoice(Booking $booking, User $artisan, array $items, ?string $note, ?array $terms = null, bool $notify = true): Booking
    {
        $this->require($booking->shop?->user_id === $artisan->id, 'Only the artisan can send an invoice.', 403);
        // A new request can be quoted straight away: sending the quote answers it.
        $waiting = $booking->status === Booking::REQUESTED && ! $booking->expires_at?->isPast();
        $this->require($waiting || in_array($booking->status, [Booking::ACCEPTED, Booking::QUOTED], true), 'You can only send a quote for a booking that isn\'t paid or closed.', 409);
        $this->require(BookingPay::open(), "Paying for bookings through Rezlify isn't open yet, so invoices can't be sent.", 422);
        $this->require($artisan->canReceivePayments(), 'Verify your ID and add your bank account before sending invoices, so we can pay you.', 422);

        $total = array_sum(array_column($items, 'amount'));
        $min = (int) AppSettings::get('booking_min_naira') * 100;
        $this->require($total >= $min, 'The invoice must be at least ₦'.number_format($min / 100).'.', 422);

        $fee = min((int) AppSettings::get('booking_fee_naira') * 100, $total);
        $charge = (int) AppSettings::get('booking_charge_naira') * 100;

        $processor = BookingPay::processorFee($total + $charge, $total - $fee);

        DB::transaction(function () use ($booking, $items, $note, $total, $fee, $charge, $terms, $processor) {
            // A new invoice replaces any payment account made for the old one.
            $booking->payments()->where('status', BookingPayment::PENDING)->update(['status' => BookingPayment::EXPIRED]);
            $booking->forceFill([
                'status' => Booking::QUOTED,
                'invoice_items' => array_values($items),
                'invoice_note' => $note !== null && trim($note) !== '' ? trim($note) : null,
                'invoice_total' => $total,
                'fee_amount' => $fee,
                'charge_amount' => $charge,
                'artisan_amount' => $total - $fee - $processor,
                'processor_fee' => $processor,
                'invoiced_at' => now(),
                'responded_at' => $booking->responded_at ?? now(),
                // The terms go with the quote; a new quote replaces them and needs agreeing again.
                'terms' => $terms,
                'due_on' => $terms['due_on'] ?? null,
                'terms_accepted_at' => null,
            ])->save();
        });

        if ($notify) {
            Emails::bookingInvoiced($booking);
        }

        return $booking->refresh();
    }

    /** The account the customer pays into. Reuses one that's still open. */
    public function startPayment(Booking $booking, User $customer, bool $acceptsTerms = false): BookingPayment
    {
        $this->require($booking->customer_id === $customer->id, 'Only the customer can pay.', 403);
        $this->require($booking->status === Booking::QUOTED, 'There\'s no invoice waiting to be paid.', 409);
        $this->require(BookingPay::open(), "Paying for bookings through Rezlify isn't open yet.", 422);

        // Paying agrees to the terms on the quote, so the customer must tick that they agree.
        if ($booking->terms) {
            $this->require($acceptsTerms || $booking->terms_accepted_at !== null, 'Please read the terms and tick that you agree before paying.', 422);
            if ($booking->terms_accepted_at === null) {
                $booking->forceFill(['terms_accepted_at' => now()])->save();
            }
        }

        $open = $booking->payments()->where('status', BookingPayment::PENDING)->latest('id')->first();
        // An earlier try may already have gone through.
        if ($open?->provider === BookingPayments::PROVIDER) {
            app(BookingPayments::class)->sync($open);
            if ($booking->refresh()->status !== Booking::QUOTED) {
                return $open->refresh();
            }
            $open->refresh();
        }
        if ($open?->isUsable() && $open->amount === $booking->customerTotal() && ($open->provider === BookingPayments::PROVIDER) === BookingPay::viaPaystack()) {
            return $open;
        }
        $open?->forceFill(['status' => BookingPayment::EXPIRED])->save();

        if (BookingPay::viaPaystack()) {
            try {
                return app(BookingPayments::class)->open($booking);
            } catch (PaymentUnavailable $e) {
                report($e);
                throw new HttpException(503, "We can't take payments right now. Please try again shortly.");
            }
        }

        $minutes = (int) AppSettings::get('payment_expires_minutes');
        try {
            $account = $this->payments->createCollection(
                $booking->reference,
                'REZLIFY / '.$booking->reference,
                $booking->customerTotal(),
                now()->addMinutes($minutes),
            );
        } catch (PaymentUnavailable $e) {
            report($e);
            throw new HttpException(503, "We can't take payments right now. Please try again shortly.");
        }

        return $booking->payments()->create([
            'provider' => (string) config('rezlify.payments.provider'),
            'provider_reference' => $account->reference,
            'account_number' => $account->accountNumber,
            'bank_name' => $account->bankName,
            'account_name' => $account->accountName,
            'amount' => $booking->customerTotal(),
            'status' => BookingPayment::PENDING,
            'expires_at' => $account->expiresAt,
        ]);
    }

    /** Money arrived. Safe to call more than once (notifications repeat). */
    public function markPaid(BookingPayment $payment, IncomingPayment $incoming): Booking
    {
        $booking = DB::transaction(function () use ($payment, $incoming) {
            $payment = BookingPayment::query()->whereKey($payment->id)->lockForUpdate()->firstOrFail();
            $booking = Booking::query()->whereKey($payment->booking_id)->lockForUpdate()->firstOrFail();

            if ($payment->status === BookingPayment::SUCCESSFUL) {
                return null; // already handled
            }
            $payload = array_merge($payment->payload ?? [], ['received' => $incoming->amount, 'raw' => $incoming->raw]);
            if ($incoming->amount < $payment->amount) {
                // Paid too little: keep waiting (they may send the rest), and let support see it.
                $payment->forceFill(['payload' => $payload + ['underpaid' => true]])->save();

                return null;
            }

            $payment->forceFill(['status' => BookingPayment::SUCCESSFUL, 'paid_at' => now(), 'payload' => $payload])->save();
            $this->ledger($booking, 'escrow', 'credit', $incoming->amount, 'Payment for booking');

            // On Paystack, money for anything but the quote as it stands is flagged and sent straight back.
            if ($payment->provider === BookingPayments::PROVIDER && ($booking->status !== Booking::QUOTED || $payment->amount !== $booking->customerTotal())) {
                $payment->forceFill(['payload' => $payload + ['stale' => true]])->save();

                return null;
            }

            if ($booking->status !== Booking::QUOTED) {
                // Paid for an old invoice, or after cancelling: held for a refund by support.
                report(new \RuntimeException("Booking {$booking->reference} paid while {$booking->status}. Needs a refund."));

                return null;
            }

            $booking->forceFill(['status' => Booking::PAID, 'paid_at' => now()])->save();

            // A package's days count from the day it's paid for.
            if ($booking->service_package_id && ($days = (int) ($booking->terms['days'] ?? 0)) > 0) {
                $due = now('Africa/Lagos')->startOfDay()->addDays($days)->toDateString();
                $booking->forceFill(['due_on' => $due, 'terms' => array_merge($booking->terms, ['due_on' => $due])])->save();
            }

            return $booking;
        });

        if ($booking) {
            BookingChat::paid($booking);
            Emails::bookingPaid($booking->fresh(['shop.user', 'customer']));
        }

        return $booking ?? $payment->booking()->firstOrFail();
    }

    /** Artisan: the job is done. The customer now has a while to confirm or report a problem. */
    public function markDone(Booking $booking, User $artisan): Booking
    {
        $this->require($booking->shop?->user_id === $artisan->id, 'Only the artisan can do this.', 403);
        $this->require($booking->status === Booking::PAID && $booking->done_at === null, 'This booking isn\'t waiting for the job to be done.', 409);

        $hours = (int) AppSettings::get('booking_release_hours');
        $booking->forceFill(['done_at' => now(), 'release_at' => now()->addHours($hours)])->save();
        Emails::bookingDone($booking, $hours);

        return $booking->refresh();
    }

    /** Customer: happy with the job. Pays the artisan. */
    public function confirm(Booking $booking, User $customer): Booking
    {
        $this->require($booking->customer_id === $customer->id, 'Only the customer can confirm.', 403);
        $this->require($booking->status === Booking::PAID, 'This booking can\'t be confirmed now.', 409);

        return $this->release($booking, 'Customer confirmed');
    }

    /** Jobs marked done whose time to report a problem is over: pay the artisans. Also retries failed payouts. */
    public function releaseDue(): int
    {
        $count = 0;
        Booking::query()
            ->where('status', Booking::PAID)
            ->whereNotNull('release_at')
            ->where('release_at', '<=', now())
            ->get()
            ->each(function (Booking $b) use (&$count) {
                $this->release($b, 'Paid automatically: no problem reported in time');
                $count++;
            });

        // Completed jobs whose transfer failed earlier.
        Booking::query()
            ->where('status', Booking::COMPLETED)
            ->whereHas('payout', fn ($q) => $q->where('status', BookingPayout::FAILED))
            ->get()
            ->each(fn (Booking $b) => $this->sendPayout($b));

        return $count;
    }

    public function dispute(Booking $booking, User $customer, string $reason, string $description): Booking
    {
        $this->require($booking->customer_id === $customer->id, 'Only the customer can report a problem.', 403);
        $this->require($booking->status === Booking::PAID, 'You can only report a problem before the artisan is paid.', 409);

        DB::transaction(function () use ($booking, $customer, $reason, $description) {
            $booking->dispute()->create([
                'opened_by' => $customer->id,
                'reason' => $reason,
                'description' => trim($description),
                'status' => 'open',
            ]);
            $booking->forceFill(['status' => Booking::DISPUTED, 'release_at' => null])->save();
        });

        Emails::bookingDisputed($booking->load('dispute'));

        return $booking->refresh();
    }

    /** Artisan: can't do the job after all. The customer gets the price back. */
    public function refundByArtisan(Booking $booking, User $artisan): Booking
    {
        $this->require($booking->shop?->user_id === $artisan->id, 'Only the artisan can do this.', 403);
        $this->require($booking->status === Booking::PAID, 'Only paid bookings can be refunded.', 409);

        return $this->refund($booking, (int) $booking->invoice_total, 'Artisan couldn\'t do the job');
    }

    /**
     * Staff decide a dispute: refund (all of the price back), release (pay the artisan) or split
     * ($refund back to the customer, the rest to the artisan less the fee).
     */
    public function resolve(Booking $booking, User $staff, string $outcome, int $refund, string $note): Booking
    {
        $this->require($booking->status === Booking::DISPUTED, 'This booking has no open dispute.', 409);
        $max = (int) $booking->invoice_total - (int) $booking->fee_amount - (int) $booking->processor_fee;
        if ($outcome === 'split') {
            $this->require($refund > 0 && $refund < $max, 'For a split, refund more than ₦0 and less than ₦'.number_format($max / 100).'.', 422);
        }

        $dispute = $booking->dispute;
        $dispute->forceFill([
            'status' => 'resolved',
            'outcome' => $outcome,
            'refund_amount' => match ($outcome) {
                'refund' => (int) $booking->invoice_total,
                'split' => $refund,
                default => 0,
            },
            'resolution_note' => trim($note),
            'resolved_by' => $staff->id,
            'resolved_at' => now(),
        ])->save();

        return match ($outcome) {
            'refund' => $this->refund($booking, (int) $booking->invoice_total, 'Refunded after our team checked your report'),
            'release' => $this->release($booking, 'Released to the artisan after a dispute'),
            'split' => $this->split($booking, $refund),
        };
    }

    /* -------------------------------- internals -------------------------------- */

    private function release(Booking $booking, string $note): Booking
    {
        DB::transaction(function () use ($booking) {
            $booking = Booking::query()->whereKey($booking->id)->lockForUpdate()->firstOrFail();
            if ($booking->ledgerEntries()->where('account', 'artisan_payable')->exists()) {
                return; // already split (e.g. retrying)
            }
            $this->ledger($booking, 'escrow', 'debit', $booking->customerTotal(), 'Released from escrow');
            $this->ledger($booking, 'platform_fees', 'credit', (int) $booking->fee_amount, 'Rezlify fee');
            if ($booking->charge_amount) {
                $this->ledger($booking, 'payment_charges', 'credit', (int) $booking->charge_amount, 'Payment charge');
            }
            $this->ledger($booking, 'processor_fees', 'credit', (int) $booking->processor_fee, 'Paystack charge');
            $this->ledger($booking, 'artisan_payable', 'credit', (int) $booking->artisan_amount, 'Owed to artisan');
            $booking->forceFill(['status' => Booking::COMPLETED, 'completed_at' => now(), 'release_at' => null])->save();
            // The work handed over is now accepted.
            $booking->deliveries()->where('status', \App\Models\BookingDelivery::SUBMITTED)->update(['status' => \App\Models\BookingDelivery::ACCEPTED, 'responded_at' => now()]);
        });

        $this->sendPayout($booking->refresh());
        // A happy customer (no refund): the artisan earns a star towards the rankings.
        $this->rankings->award($booking);
        Emails::bookingCompleted($booking->fresh(['shop.user', 'customer']));

        return $booking->refresh();
    }

    /** Part back to the customer, the rest (less the fee) to the artisan. */
    private function split(Booking $booking, int $refund): Booking
    {
        $this->sendRefund($booking, $refund, 'Part refund after a dispute');
        $toArtisan = max(0, (int) $booking->invoice_total - $refund - (int) $booking->fee_amount - (int) $booking->processor_fee);

        DB::transaction(function () use ($booking, $toArtisan, $refund) {
            $this->ledger($booking, 'escrow', 'debit', $booking->customerTotal() - $refund, 'Released from escrow');
            $this->ledger($booking, 'platform_fees', 'credit', (int) $booking->fee_amount, 'Rezlify fee');
            if ($booking->charge_amount) {
                $this->ledger($booking, 'payment_charges', 'credit', (int) $booking->charge_amount, 'Payment charge');
            }
            $this->ledger($booking, 'processor_fees', 'credit', (int) $booking->processor_fee, 'Paystack charge');
            $this->ledger($booking, 'artisan_payable', 'credit', $toArtisan, 'Owed to artisan');
            $booking->forceFill([
                'status' => Booking::COMPLETED,
                'artisan_amount' => $toArtisan,
                'refunded_amount' => $refund,
                'refunded_at' => now(),
                'completed_at' => now(),
                'release_at' => null,
            ])->save();
        });

        $this->sendPayout($booking->refresh());
        Emails::bookingRefunded($booking->fresh(['shop.user', 'customer']), 'Part refund after our team checked your report');
        Emails::bookingCompleted($booking->fresh(['shop.user', 'customer']));

        return $booking->refresh();
    }

    private function refund(Booking $booking, int $amount, string $why): Booking
    {
        $this->sendRefund($booking, $amount, $why);

        DB::transaction(function () use ($booking, $amount) {
            // The payment charge went to the bank, so it isn't returned.
            if ($booking->charge_amount) {
                $this->ledger($booking, 'escrow', 'debit', (int) $booking->charge_amount, 'Payment charge (not refundable)');
                $this->ledger($booking, 'payment_charges', 'credit', (int) $booking->charge_amount, 'Payment charge');
            }
            $booking->forceFill([
                'status' => Booking::REFUNDED,
                'refunded_amount' => $amount,
                'refunded_at' => now(),
                'release_at' => null,
            ])->save();
        });
        Emails::bookingRefunded($booking->fresh(['shop.user', 'customer']), $why);

        return $booking->refresh();
    }

    private function sendRefund(Booking $booking, int $amount, string $why): void
    {
        // Not money for an old quote, which goes back by itself.
        $payment = $booking->payments()->where('status', BookingPayment::SUCCESSFUL)->whereNull('payload->stale')->latest('id')->first();
        $this->require($payment !== null, 'No payment found to refund.', 409);

        $reference = "{$booking->reference}-R";
        try {
            if ($payment->provider === BookingPayments::PROVIDER) {
                app(Paystack::class)->refund((string) $payment->provider_reference, $amount);
                $result = new TransferResult('successful', $reference);
            } else {
                $result = $this->payments->refundCollection((string) $payment->provider_reference, $amount, $reference);
            }
        } catch (PaymentUnavailable $e) {
            report($e);
            throw new HttpException(503, "We couldn't send the refund right now. Please try again shortly.");
        }
        $this->require(! $result->failed(), $result->message ?? 'The refund failed. Please try again.', 502);

        DB::transaction(function () use ($booking, $payment, $amount, $result, $reference, $why) {
            $payment->forceFill(['refund_reference' => $result->providerReference ?? $reference])->save();
            $this->ledger($booking, 'escrow', 'debit', $amount, $why);
            $this->ledger($booking, 'refunds', 'credit', $amount, 'Refund sent');
        });
    }

    private function sendPayout(Booking $booking): void
    {
        $artisan = $booking->shop?->user()->with('defaultPayoutAccount')->first();
        $account = $artisan?->defaultPayoutAccount;
        $payout = $booking->payout()->first();

        if ($payout?->status === BookingPayout::SUCCESSFUL || ! $artisan || (int) $booking->artisan_amount <= 0) {
            return;
        }
        $payout ??= new BookingPayout(['booking_id' => $booking->id, 'user_id' => $artisan->id, 'amount' => (int) $booking->artisan_amount]);
        if (! $account) {
            $payout->forceFill(['status' => BookingPayout::FAILED, 'failure_reason' => 'No bank account on file'])->save();
            report(new \RuntimeException("No payout account for artisan of booking {$booking->reference}"));

            return;
        }

        $viaPaystack = $booking->payments()->where('provider', BookingPayments::PROVIDER)->where('status', BookingPayment::SUCCESSFUL)->whereNull('payload->stale')->exists();

        // An earlier try may have gone through although we never heard: never send again without asking.
        if ($viaPaystack && str_starts_with((string) $payout->provider_reference, 'rzb-')) {
            $earlier = app(PaystackTransfers::class)->lookup((string) $payout->provider_reference);
            if ($earlier === 'successful') {
                $this->completePayout($booking, $payout, (string) $payout->provider_reference);

                return;
            }
            if ($earlier === 'processing' || $earlier === null) {
                return;
            }
        }

        // A fresh reference per attempt, so a retry is never mistaken for the failed one.
        $reference = $viaPaystack ? 'rzb-'.strtolower($booking->reference).'-'.now()->format('ymdHis') : "{$booking->reference}-P".now()->format('ymdHis');
        $payout->forceFill([
            'payout_account_id' => $account->id,
            'amount' => (int) $booking->artisan_amount,
            'status' => BookingPayout::PROCESSING,
            'provider_reference' => $reference,
            'failure_reason' => null,
        ])->save();

        try {
            $result = $viaPaystack
                ? app(PaystackTransfers::class)->send($account, (int) $booking->artisan_amount, $reference, "Rezlify {$booking->reference}")
                : $this->payments->transfer($account, (int) $booking->artisan_amount, $reference, "Rezlify {$booking->reference}");
        } catch (PaymentUnavailable $e) {
            report($e);
            $payout->forceFill(['status' => BookingPayout::FAILED, 'failure_reason' => 'Payment provider unavailable'])->save();

            return;
        }
        if ($result->failed()) {
            $payout->forceFill(['status' => BookingPayout::FAILED, 'failure_reason' => $result->message])->save();

            return;
        }
        if (! $result->succeeded()) {
            return; // still processing
        }

        $this->completePayout($booking, $payout, $result->providerReference ?? $reference);
    }

    /** The money reached the artisan. Safe to call more than once. */
    public function completePayout(Booking $booking, BookingPayout $payout, string $providerReference): void
    {
        DB::transaction(function () use ($booking, $payout, $providerReference) {
            if (BookingPayout::query()->whereKey($payout->id)->lockForUpdate()->value('status') === BookingPayout::SUCCESSFUL) {
                return;
            }
            $payout->forceFill(['status' => BookingPayout::SUCCESSFUL, 'provider_reference' => $providerReference, 'sent_at' => now(), 'failure_reason' => null])->save();
            $this->ledger($booking, 'artisan_payable', 'debit', (int) $booking->artisan_amount, 'Paid out to artisan');
        });
    }

    private function ledger(Booking $booking, string $account, string $direction, int $amount, string $description): void
    {
        if ($amount <= 0) {
            return;
        }
        LedgerEntry::create([
            'booking_id' => $booking->id,
            'account' => $account,
            'direction' => $direction,
            'amount' => $amount,
            'description' => "{$description} ({$booking->reference})",
        ]);
    }

    private function require(bool $ok, string $message, int $status = 422): void
    {
        if (! $ok) {
            throw new HttpException($status, $message);
        }
    }
}
