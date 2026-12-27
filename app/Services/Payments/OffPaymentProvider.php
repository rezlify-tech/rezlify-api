<?php

namespace App\Services\Payments;

use App\Models\Order;
use App\Models\Payment;
use App\Models\PayoutAccount;
use Carbon\CarbonInterface;
use Illuminate\Http\Request;

/**
 * Stands in on a server with no real bank provider. It gives out no account numbers and never
 * reports money as received, sent or refunded.
 */
class OffPaymentProvider implements PaymentProvider
{
    private const WHY = 'Bank payments are not set up yet.';

    public function createAccount(Order $order, int $amount, CarbonInterface $expiresAt): PaymentAccount
    {
        throw new PaymentUnavailable(self::WHY);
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
        return new TransferResult('failed', null, self::WHY);
    }

    public function refund(Payment $payment, int $amount, string $reference): TransferResult
    {
        return new TransferResult('failed', null, self::WHY);
    }

    public function createCollection(string $ourReference, string $accountLabel, int $amount, CarbonInterface $expiresAt): PaymentAccount
    {
        throw new PaymentUnavailable(self::WHY);
    }

    public function refundCollection(string $collectionReference, int $amount, string $reference): TransferResult
    {
        return new TransferResult('failed', null, self::WHY);
    }
}
