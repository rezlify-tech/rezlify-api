<?php

namespace App\Services\Payments;

use App\Models\PayoutAccount;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Sends money out of Rezlify's Paystack balance to a business's bank account (Paystack Transfers).
 * Needs "Confirm transfers before sending" switched off in the Paystack dashboard, or every transfer waits for an OTP.
 */
class PaystackTransfers
{
    private function http(): PendingRequest
    {
        return Http::baseUrl(rtrim((string) config('services.paystack.base_url'), '/'))
            ->withToken((string) config('services.paystack.secret_key'))
            ->acceptJson()
            ->timeout(20);
    }

    /**
     * Pays $amount (kobo) to the account. $reference is ours, unique per attempt (Paystack: 16 to 50 characters,
     * lowercase letters, digits, "-" and "_").
     *
     * @throws PaymentUnavailable when Paystack could not be reached or the account could not be registered
     */
    public function send(PayoutAccount $to, int $amount, string $reference, string $narration): TransferResult
    {
        $recipient = $this->recipient($to);

        try {
            $response = $this->http()->post('/transfer', [
                'source' => 'balance',
                'amount' => $amount,
                'currency' => 'NGN',
                'recipient' => $recipient,
                'reason' => mb_substr($narration, 0, 100),
                'reference' => $reference,
            ]);
        } catch (Throwable $e) {
            throw new PaymentUnavailable('Could not reach Paystack: '.$e->getMessage(), 0, $e);
        }

        $status = (string) $response->json('data.status', '');
        $message = (string) ($response->json('message') ?? $response->status());

        if ($response->successful() && $response->json('status')) {
            return match ($status) {
                'success' => new TransferResult('successful', $reference),
                'otp' => new TransferResult('failed', null, 'Paystack is waiting for a transfer approval code. Turn off "Confirm transfers before sending" in the Paystack dashboard.'),
                'failed', 'reversed' => new TransferResult('failed', null, 'Paystack could not send the transfer.'),
                default => new TransferResult('processing', $reference),
            };
        }

        // Not enough in the Paystack balance is the one a person must fix; the next run tries again.
        return new TransferResult('failed', null, $message);
    }

    /**
     * What Paystack says about a transfer we made: successful, failed, or processing. Null when we couldn't ask.
     */
    public function status(string $reference): ?string
    {
        try {
            $response = $this->http()->get('/transfer/verify/'.rawurlencode($reference));
        } catch (Throwable $e) {
            report($e);

            return null;
        }

        if (! $response->successful() || ! $response->json('status')) {
            return null;
        }

        return match ((string) $response->json('data.status')) {
            'success' => 'successful',
            'failed', 'reversed', 'rejected', 'blocked' => 'failed',
            default => 'processing',
        };
    }

    /**
     * Like status(), but tells "Paystack has no such transfer" (safe to send again) from "couldn't ask" (null).
     */
    public function lookup(string $reference): ?string
    {
        try {
            $response = $this->http()->get('/transfer/verify/'.rawurlencode($reference));
        } catch (Throwable $e) {
            report($e);

            return null;
        }

        if ($response->status() === 404 || ($response->status() === 400 && str_contains(strtolower((string) $response->json('message')), 'not found'))) {
            return 'not_found';
        }
        if (! $response->successful() || ! $response->json('status')) {
            return null;
        }

        return match ((string) $response->json('data.status')) {
            'success' => 'successful',
            'failed', 'reversed', 'rejected', 'blocked' => 'failed',
            default => 'processing',
        };
    }

    /** Paystack's code for the account, made once and kept. */
    private function recipient(PayoutAccount $to): string
    {
        if (filled($to->paystack_recipient)) {
            return (string) $to->paystack_recipient;
        }

        try {
            $response = $this->http()->post('/transferrecipient', [
                'type' => 'nuban',
                'name' => $to->account_name,
                'account_number' => (string) $to->account_number,
                'bank_code' => $to->bank_code,
                'currency' => 'NGN',
            ]);
        } catch (Throwable $e) {
            throw new PaymentUnavailable('Could not reach Paystack: '.$e->getMessage(), 0, $e);
        }

        $code = $response->json('data.recipient_code');
        if (! $response->successful() || ! $response->json('status') || ! $code) {
            throw new PaymentUnavailable('Paystack would not take this bank account: '.($response->json('message') ?? $response->status()));
        }

        $to->forceFill(['paystack_recipient' => $code])->save();

        return (string) $code;
    }
}
