<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Booking;
use App\Models\BookingDispute;
use App\Models\BookingPayment;
use App\Services\Bookings\BookingMoney;
use App\Services\Payments\FakePaymentProvider;
use App\Services\Payments\PaymentProvider;
use App\Support\BookingTerms;
use App\Support\ReceiptCode;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Paying for a booking (see App\Services\Bookings\BookingMoney):
 *   POST /api/bookings/{id}/invoice   { items: [{label, amount (naira)}], note?, terms? }   artisan (terms required for professionals)
 *   POST /api/bookings/{id}/pay       { accept_terms? }                            customer: get the account to pay into
 *   GET  /api/bookings/{id}/contract                                               either side, once the terms are agreed
 *   POST /api/bookings/{id}/simulate-payment                                       local testing only
 *   POST /api/bookings/{id}/done                                                   artisan: job done
 *   POST /api/bookings/{id}/confirm                                                customer: happy, pay the artisan
 *   POST /api/bookings/{id}/dispute   { reason, description }                      customer: report a problem
 *   POST /api/bookings/{id}/refund                                                 artisan: can't do it, refund
 *   GET  /api/bookings/{id}/receipt                                                either side, once paid
 */
class BookingMoneyController extends Controller
{
    public function __construct(private BookingMoney $money, private BookingController $bookings) {}

    public function invoice(Request $request, string $id): JsonResponse
    {
        $booking = $this->find($request, $id);
        $needsTerms = BookingTerms::required($booking);

        $data = $request->validate([
            'items' => ['required', 'array', 'min:1', 'max:20'],
            'items.*.label' => ['required', 'string', 'min:2', 'max:80'],
            'items.*.amount' => ['required', 'integer', 'min:1', 'max:50000000'],
            'note' => ['nullable', 'string', 'max:500'],
            ...BookingTerms::rules($needsTerms),
        ], [
            'items.required' => 'Add at least one line, e.g. "Sewing: 2 senators".',
            'items.*.label.required' => 'Describe each line.',
            'items.*.amount.required' => 'Enter an amount for each line.',
            'items.*.amount.integer' => 'Enter amounts in whole naira, e.g. 15000.',
            ...BookingTerms::messages(),
        ]);

        $items = array_map(fn ($i) => ['label' => trim($i['label']), 'amount' => (int) $i['amount'] * 100], $data['items']);
        $terms = BookingTerms::clean($data['terms'] ?? null);
        $booking = $this->money->sendInvoice($booking, $request->user(), $items, $data['note'] ?? null, $terms);
        // The quote also goes into the project chat as a card.
        \App\Services\Bookings\BookingChat::quoteSent($booking);

        return $this->respond($request, $booking, $terms ? 'Quote and terms sent. Once they pay, this is your agreement.' : 'Invoice sent. We\'ll tell you when they pay.');
    }

    public function pay(Request $request, string $id): JsonResponse
    {
        $request->validate(['accept_terms' => ['sometimes', 'boolean']]);
        $booking = $this->find($request, $id);
        $this->money->startPayment($booking, $request->user(), $request->boolean('accept_terms'));

        return $this->respond($request, $booking, \App\Support\BookingPay::viaPaystack() ? 'Pay on Paystack to confirm your booking.' : 'Transfer the exact amount to the account below.');
    }

    /** Local testing only (fake provider, never in production): pretend the customer paid. */
    public function simulatePayment(Request $request, string $id): JsonResponse
    {
        abort_if(! app()->environment(['local', 'testing']) || config('rezlify.payments.provider') !== 'fake', 404);

        $booking = $this->find($request, $id);
        $payment = $booking->payments()->where('status', BookingPayment::PENDING)->latest('id')->firstOrFail();
        abort_if($payment->provider !== 'fake', 404);
        FakePaymentProvider::pay((string) $payment->provider_reference, (int) $payment->amount);
        $this->money->markPaid($payment, app(PaymentProvider::class)->confirm((string) $payment->provider_reference));

        return $this->respond($request, $booking, 'Payment received.');
    }

    public function done(Request $request, string $id): JsonResponse
    {
        $booking = $this->money->markDone($this->find($request, $id), $request->user());

        return $this->respond($request, $booking, 'Marked as done. You\'ll be paid when the customer confirms, or automatically if they report no problem in time.');
    }

    public function confirm(Request $request, string $id): JsonResponse
    {
        $booking = $this->money->confirm($this->find($request, $id), $request->user());

        return $this->respond($request, $booking, 'Thanks! The artisan is being paid.');
    }

    public function dispute(Request $request, string $id): JsonResponse
    {
        $data = $request->validate([
            'reason' => ['required', Rule::in(array_keys(BookingDispute::REASONS))],
            'description' => ['required', 'string', 'min:10', 'max:2000'],
        ], ['description.min' => 'Tell us a little more about what went wrong.']);

        $booking = $this->money->dispute($this->find($request, $id), $request->user(), $data['reason'], $data['description']);

        return $this->respond($request, $booking, 'Problem reported. The money stays held while our team looks into it, usually within 2 working days.');
    }

    public function refund(Request $request, string $id): JsonResponse
    {
        $booking = $this->money->refundByArtisan($this->find($request, $id), $request->user());

        return $this->respond($request, $booking, 'Refunded. The customer gets their money back.');
    }

    /** A receipt for either side, once paid. Amounts in naira. */
    public function receipt(Request $request, string $id): JsonResponse
    {
        $b = $this->find($request, $id);
        abort_unless($b->paid_at !== null, 404, 'There\'s no receipt until the booking is paid.');
        $isArtisan = $b->shop?->user_id === $request->user()->id;
        $naira = fn (?int $kobo) => $kobo === null ? null : intdiv($kobo, 100);

        return response()->json(['data' => [
            'reference' => $b->reference,
            'status' => $b->status,
            'viewer' => $isArtisan ? 'artisan' : 'customer',
            'trade' => $b->tradeName(),
            'artisan' => ['name' => $b->shop?->name, 'slug' => $b->shop?->slug, 'place' => trim(($b->shop?->city?->name ?? '').', '.($b->shop?->state?->name ?? ''), ', ')],
            'customer' => ['name' => $b->customer?->name],
            'items' => collect($b->invoice_items ?? [])->map(fn ($i) => ['label' => $i['label'], 'amount' => $naira((int) $i['amount'])])->values(),
            'total' => $naira((int) $b->invoice_total),
            'charge' => $naira((int) $b->charge_amount),
            'paid' => $naira($b->customerTotal()),
            'fee' => $isArtisan ? $naira((int) $b->fee_amount) : null,
            'artisanAmount' => $isArtisan ? $naira((int) $b->artisan_amount) : null,
            'processorFee' => $isArtisan ? (int) $b->processor_fee / 100 : null,
            'refunded' => $naira($b->refunded_amount),
            'paidAt' => $b->paid_at?->toIso8601String(),
            'completedAt' => $b->completed_at?->toIso8601String(),
            'refundedAt' => $b->refunded_at?->toIso8601String(),
            'verifyCode' => ReceiptCode::forBooking($b),
            'verifyUrl' => ReceiptCode::url(ReceiptCode::forBooking($b)),
        ]]);
    }

    /**
     * The agreement, for either side, once the customer has agreed to the terms by paying:
     * who, what, how much, by when, and how the money is held. Amounts in naira.
     */
    public function contract(Request $request, string $id): JsonResponse
    {
        $b = $this->find($request, $id);
        abort_unless($b->terms && $b->terms_accepted_at !== null && $b->paid_at !== null, 404, 'There\'s no agreement until the customer accepts the terms and pays.');
        $isArtisan = $b->shop?->user_id === $request->user()->id;
        $naira = fn (?int $kobo) => $kobo === null ? null : intdiv($kobo, 100);

        return response()->json(['data' => [
            'reference' => $b->reference,
            'status' => $b->status,
            'viewer' => $isArtisan ? 'provider' : 'customer',
            'service' => $b->tradeName(),
            'mode' => $b->mode,
            'provider' => [
                'business' => $b->shop?->name,
                'slug' => $b->shop?->slug,
                'name' => $b->shop?->user?->name,
                'place' => trim(($b->shop?->city?->name ?? '').', '.($b->shop?->state?->name ?? ''), ', '),
            ],
            'customer' => ['name' => $b->customer?->name],
            'terms' => BookingTerms::present($b),
            'items' => collect($b->invoice_items ?? [])->map(fn ($i) => ['label' => $i['label'], 'amount' => $naira((int) $i['amount'])])->values(),
            'note' => $b->invoice_note,
            'total' => $naira((int) $b->invoice_total),
            'charge' => $naira((int) $b->charge_amount),
            'customerTotal' => $naira($b->customerTotal()),
            'fee' => $isArtisan ? $naira((int) $b->fee_amount) : null,
            'providerAmount' => $isArtisan ? $naira((int) $b->artisan_amount) : null,
            'processorFee' => $isArtisan ? (int) $b->processor_fee / 100 : null,
            'quotedAt' => $b->invoiced_at?->toIso8601String(),
            'acceptedAt' => $b->terms_accepted_at->toIso8601String(),
            'paidAt' => $b->paid_at?->toIso8601String(),
            'doneAt' => $b->done_at?->toIso8601String(),
            'completedAt' => $b->completed_at?->toIso8601String(),
            'refundedAt' => $b->refunded_at?->toIso8601String(),
            'releaseHours' => (int) \App\Support\AppSettings::get('booking_release_hours'),
        ]]);
    }

    private function find(Request $request, string $id): Booking
    {
        return $this->bookings->findFor($request->user(), $id);
    }

    private function respond(Request $request, Booking $booking, string $message): JsonResponse
    {
        $fresh = $this->bookings->findFor($request->user(), $booking->id);

        return response()->json(['data' => $this->bookings->present($fresh, $request->user()), 'message' => $message]);
    }
}
