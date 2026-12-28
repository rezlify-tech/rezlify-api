<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\SiteGalleryPurchase;
use App\Models\SiteOrder;
use App\Services\Payments\GalleryPackPayments;
use App\Services\Payments\Paystack;
use App\Services\Payments\SiteOrderPayments;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SitePaymentController extends Controller
{
    /**
     * POST /api/webhooks/paystack: Paystack tells us a customer paid.
     * Checked by signature, then confirmed by asking Paystack directly; the notice's own numbers are never trusted.
     */
    public function paystack(Request $request, Paystack $paystack, SiteOrderPayments $payments, GalleryPackPayments $packs, \App\Services\Payments\BookPayments $books, \App\Services\Payments\BookSalePayments $bookSales, \App\Services\Payments\SitePublishPayments $publishing, \App\Services\Payments\SiteOrderPayouts $payouts): JsonResponse
    {
        if (! $paystack->validSignature($request->getContent(), $request->header('x-paystack-signature'))) {
            return response()->json(['ok' => false], 401);
        }

        if ($request->input('event') === 'charge.success') {
            $reference = (string) $request->input('data.reference');
            $order = $reference !== '' ? SiteOrder::query()->where('payment_reference', $reference)->first() : null;
            if ($order) {
                $payments->sync($order);
            }

            // More room in a client project.
            // A sermon book being published.
            $bookPurchase = $reference !== '' ? \App\Models\SermonBookPurchase::query()->where('reference', $reference)->first() : null;
            if ($bookPurchase) {
                $books->sync($bookPurchase);
            }

            // A reader buying a book.
            $bookSale = $reference !== '' ? \App\Models\BookSale::query()->where('reference', $reference)->first() : null;
            if ($bookSale) {
                $bookSales->sync($bookSale);
            }

            $purchase = $reference !== '' ? SiteGalleryPurchase::query()->where('reference', $reference)->first() : null;
            if ($purchase) {
                $packs->sync($purchase);
            }

            // Putting a website live.
            $publish = $reference !== '' ? \App\Models\SitePublishPayment::query()->where('reference', $reference)->first() : null;
            if ($publish) {
                $publishing->sync($publish);
            }
        }

        // Removing the Rezlify mark from an event's attending pictures.
        if ($request->input('event') === 'charge.success') {
            $markPayment = \App\Models\FlyerMarkPayment::query()->where('reference', (string) $request->input('data.reference'))->first();
            if ($markPayment) {
                app(\App\Services\Payments\FlyerMarkPayments::class)->sync($markPayment);
            }
        }

        // Sponsored ads.
        if ($request->input('event') === 'charge.success') {
            $sponsor = \App\Models\SponsorPayment::query()->where('reference', (string) $request->input('data.reference'))->first();
            if ($sponsor) {
                app(\App\Services\Payments\SponsorPayments::class)->sync($sponsor);
            }
        }

        // Posting a property.
        if ($request->input('event') === 'charge.success') {
            $posting = \App\Models\PropertyFeePayment::query()->where('reference', (string) $request->input('data.reference'))->first();
            if ($posting) {
                app(\App\Services\Payments\PropertyFeePayments::class)->sync($posting);
            }
        }

        // Extra AI tries.
        if ($request->input('event') === 'charge.success') {
            $topUp = \App\Models\AiTopUp::query()->where('reference', (string) $request->input('data.reference'))->first();
            if ($topUp) {
                app(\App\Services\Payments\AiTopUpPayments::class)->sync($topUp);
            }
        }

        // A payout to a business finished (or failed): ask Paystack, then update it.
        if (in_array($request->input('event'), ['transfer.success', 'transfer.failed', 'transfer.reversed'], true)) {
            $payouts->settleReference((string) $request->input('data.reference'));
        }

        // Paystack finished checking a seller's BVN against their bank account.
        if (in_array($request->input('event'), ['customeridentification.success', 'customeridentification.failed'], true)) {
            app(\App\Services\Identity\PaystackIdChecks::class)->settle((string) $request->input('event'), (array) $request->input('data', []));
        }

        // Someone buying an event ticket.
        if ($request->input('event') === 'charge.success') {
            $ticketOrder = \App\Models\EventOrder::query()->where('reference', (string) $request->input('data.reference'))->first();
            if ($ticketOrder) {
                app(\App\Services\Payments\EventTicketPayments::class)->sync($ticketOrder);
            }
        }

        // A Buy now order: the buyer paid, or the seller's transfer finished.
        if ($request->input('event') === 'charge.success') {
            $buyNow = \App\Models\Payment::query()->where('provider', 'paystack')->where('provider_reference', (string) $request->input('data.reference'))->first();
            if ($buyNow) {
                app(\App\Services\Payments\BuyNowPayments::class)->sync($buyNow);
            }
        }
        if (in_array($request->input('event'), ['transfer.success', 'transfer.failed', 'transfer.reversed'], true)) {
            app(\App\Services\Payments\BuyNowPayments::class)->settlePayout((string) $request->input('data.reference'));
        }

        // A booking: the customer paid, or the artisan's transfer finished.
        if ($request->input('event') === 'charge.success') {
            $booked = \App\Models\BookingPayment::query()->where('provider', 'paystack')->where('provider_reference', (string) $request->input('data.reference'))->first();
            if ($booked) {
                app(\App\Services\Payments\BookingPayments::class)->sync($booked);
            }
        }
        if (in_array($request->input('event'), ['transfer.success', 'transfer.failed', 'transfer.reversed'], true)) {
            app(\App\Services\Payments\BookingPayments::class)->settlePayout((string) $request->input('data.reference'));
        }

        // Always answer 200 for a genuine notice, so Paystack doesn't keep retrying ones that aren't ours.
        return response()->json(['ok' => true]);
    }
}
