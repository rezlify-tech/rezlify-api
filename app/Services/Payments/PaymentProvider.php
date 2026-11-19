<?php

namespace App\Services\Payments;

use App\Models\Order;
use App\Models\Payment;
use App\Models\PayoutAccount;
use Carbon\CarbonInterface;
use Illuminate\Http\Request;

/**
 * Collects buyers' money into escrow. VFD in production; a fake one for local testing.
 * Choose with PAYMENT_PROVIDER in .env (see config/rezlify.php).
 */
interface PaymentProvider
{
    /** A one-time account (bank transfer) for this order, valid until $expiresAt. */
    public function createAccount(Order $order, int $amount, CarbonInterface $expiresAt): PaymentAccount;

    /**
     * Read a payment notification. Returns null if it isn't genuine (bad signature)
     * or isn't a successful payment.
     */
    public function parseWebhook(Request $request): ?IncomingPayment;

    /**
     * Ask the provider directly whether money arrived for this reference.
     * We always double-check a notification this way before trusting it.
     */
    public function confirm(string $reference): ?IncomingPayment;

    /** Pay a seller: transfer to their verified bank account. $reference is ours and must be unique. */
    public function transfer(PayoutAccount $to, int $amount, string $reference, string $narration): TransferResult;

    /** Send money back to the buyer (to the account it came from). */
    public function refund(Payment $payment, int $amount, string $reference): TransferResult;

    /**
     * A one-time account for anything else people pay us for (e.g. a booking), identified by our
     * own reference. $accountLabel is what the payer sees as the account name.
     */
    public function createCollection(string $ourReference, string $accountLabel, int $amount, CarbonInterface $expiresAt): PaymentAccount;

    /** Send money back to whoever paid into the collection with this provider reference. */
    public function refundCollection(string $collectionReference, int $amount, string $reference): TransferResult;
}
