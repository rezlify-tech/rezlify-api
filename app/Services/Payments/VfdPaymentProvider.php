<?php

namespace App\Services\Payments;

use App\Models\Order;
use App\Models\Payment;
use App\Models\PayoutAccount;
use Carbon\CarbonInterface;
use Illuminate\Http\Request;

/**
 * VFD Microfinance Bank: dynamic virtual accounts for collections, and transfers for payouts.
 * To be connected with your VFD credentials and API docs (we'll wire it in before launch).
 */
class VfdPaymentProvider implements PaymentProvider
{
    public function createAccount(Order $order, int $amount, CarbonInterface $expiresAt): PaymentAccount
    {
        throw new PaymentUnavailable('VFD isn\'t connected yet. Use PAYMENT_PROVIDER=fake until it is.');
    }

    public function parseWebhook(Request $request): ?IncomingPayment
    {
        return null;
    }

    public function confirm(string $reference): ?IncomingPayment
    {
        return null;
    }

    public function transfer(PayoutAccount $to, int $amount, string $reference, string $narration): TransferResult
    {
        throw new PaymentUnavailable('VFD isn\'t connected yet.');
    }

    public function refund(Payment $payment, int $amount, string $reference): TransferResult
    {
        throw new PaymentUnavailable('VFD isn\'t connected yet.');
    }

    public function createCollection(string $ourReference, string $accountLabel, int $amount, CarbonInterface $expiresAt): PaymentAccount
    {
        throw new PaymentUnavailable('VFD isn\'t connected yet. Use PAYMENT_PROVIDER=fake until it is.');
    }

    public function refundCollection(string $collectionReference, int $amount, string $reference): TransferResult
    {
        throw new PaymentUnavailable('VFD isn\'t connected yet.');
    }
}
