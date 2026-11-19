<?php

namespace App\Services\Payments;

use App\Models\Order;
use App\Models\Payment;
use App\Models\PayoutAccount;
use Carbon\CarbonInterface;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * A stand-in for local development and tests: hands out pretend account numbers and lets you
 * "pay" with POST /api/orders/{id}/simulate-payment. Never used in production.
 */
class FakePaymentProvider implements PaymentProvider
{
    public function createAccount(Order $order, int $amount, CarbonInterface $expiresAt): PaymentAccount
    {
        return $this->createCollection($order->reference, 'REZLIFY / '.$order->reference, $amount, $expiresAt);
    }

    public function createCollection(string $ourReference, string $accountLabel, int $amount, CarbonInterface $expiresAt): PaymentAccount
    {
        return new PaymentAccount(
            reference: 'fake_'.Str::lower((string) Str::ulid()),
            accountNumber: '99'.str_pad((string) random_int(0, 99_999_999), 8, '0', STR_PAD_LEFT),
            bankName: 'Rezlify Test Bank',
            accountName: $accountLabel,
            expiresAt: $expiresAt,
        );
    }

    public function refundCollection(string $collectionReference, int $amount, string $reference): TransferResult
    {
        return config('rezlify.payments.fake_transfers_fail')
            ? new TransferResult('failed', null, 'Test: the refund failed.')
            : new TransferResult('successful', 'fake_rf_'.$reference);
    }

    /** Pretend money arrived (used by the simulate endpoint and tests). */
    public static function pay(string $reference, int $amount): void
    {
        Cache::put("fake-payment:{$reference}", $amount, now()->addDay());
    }

    public function parseWebhook(Request $request): ?IncomingPayment
    {
        $reference = (string) $request->input('reference');
        $amount = Cache::get("fake-payment:{$reference}");

        return $amount ? new IncomingPayment($reference, (int) $amount, $request->all()) : null;
    }

    public function confirm(string $reference): ?IncomingPayment
    {
        $amount = Cache::get("fake-payment:{$reference}");

        return $amount ? new IncomingPayment($reference, (int) $amount) : null;
    }

    /** Transfers succeed unless FAKE_TRANSFERS_FAIL=true (to test failed payouts). */
    public function transfer(PayoutAccount $to, int $amount, string $reference, string $narration): TransferResult
    {
        return config('rezlify.payments.fake_transfers_fail')
            ? new TransferResult('failed', null, 'Test: the bank declined the transfer.')
            : new TransferResult('successful', 'fake_tx_'.$reference);
    }

    public function refund(Payment $payment, int $amount, string $reference): TransferResult
    {
        return config('rezlify.payments.fake_transfers_fail')
            ? new TransferResult('failed', null, 'Test: the refund failed.')
            : new TransferResult('successful', 'fake_rf_'.$reference);
    }
}
