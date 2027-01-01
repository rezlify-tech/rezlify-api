<?php

namespace App\Services\Payments;

use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Paystack's hosted checkout, for customers paying website orders. The money lands with Rezlify.
 * We never trust a notification on its own: we ask Paystack directly before marking anything paid.
 */
class Paystack
{
    /** Without a key the shop falls back to settling orders directly with the business. */
    public static function enabled(): bool
    {
        return filled(config('services.paystack.secret_key'));
    }

    /** Customers may pay online on business websites: a key is set and staff have not switched it off. */
    public static function customersCanPay(): bool
    {
        return self::enabled() && \App\Support\AppSettings::get('site_online_payments') !== 'off';
    }

    /** This website can take online payments: they are on for everyone, the owner has not switched them off, and there is a verified bank account to pay. */
    public static function siteCanTakePayments(\App\Models\Site $site): bool
    {
        return self::customersCanPay()
            && $site->getAttribute('online_payments') !== false
            && $site->user?->defaultPayoutAccount !== null;
    }

    private function http()
    {
        return Http::baseUrl(rtrim((string) config('services.paystack.base_url'), '/'))
            ->withToken((string) config('services.paystack.secret_key'))
            ->acceptJson()
            ->timeout(15);
    }

    /**
     * Starts a payment; the customer is sent to the returned address to pay. $amount is in kobo.
     *
     * @return array{url: string, reference: string}
     *
     * @throws PaymentUnavailable
     */
    public function initialize(string $reference, int $amount, string $email, string $callbackUrl, array $metadata = []): array
    {
        try {
            $response = $this->http()->post('/transaction/initialize', [
                'email' => $email,
                'amount' => $amount,
                'currency' => 'NGN',
                'reference' => $reference,
                'callback_url' => $callbackUrl,
                'metadata' => $metadata,
            ]);
        } catch (Throwable $e) {
            throw new PaymentUnavailable('Could not reach Paystack: '.$e->getMessage(), 0, $e);
        }

        $url = $response->json('data.authorization_url');
        if (! $response->successful() || ! $response->json('status') || ! $url) {
            throw new PaymentUnavailable('Paystack refused the payment: '.($response->json('message') ?? $response->status()));
        }

        return ['url' => $url, 'reference' => (string) $response->json('data.reference', $reference)];
    }

    /**
     * What Paystack says about this payment right now.
     * status is "success", "failed", "abandoned", "pending", "not_found", or "unknown" when we couldn't ask.
     *
     * @return array{status: string, amount: int, currency: string}
     */
    public function verify(string $reference): array
    {
        try {
            $response = $this->http()->get('/transaction/verify/'.rawurlencode($reference));
        } catch (Throwable $e) {
            report($e);

            return ['status' => 'unknown', 'amount' => 0, 'currency' => '', 'fees' => 0];
        }

        if ($response->status() === 404) {
            return ['status' => 'not_found', 'amount' => 0, 'currency' => '', 'fees' => 0];
        }
        if (! $response->successful() || ! $response->json('status')) {
            return ['status' => 'unknown', 'amount' => 0, 'currency' => '', 'fees' => 0];
        }

        return [
            'status' => (string) $response->json('data.status', 'unknown'),
            'amount' => (int) $response->json('data.amount', 0),
            'currency' => (string) $response->json('data.currency', ''),
            // What Paystack charges us for this payment, in kobo.
            'fees' => (int) $response->json('data.fees', 0),
            // For a card that may be charged again, when the person agreed to a plan.
            'authorization' => (array) $response->json('data.authorization', []),
        ];
    }

    /**
     * Charges a saved card again. What happened is then asked with verify(), never taken from this answer.
     *
     * @throws PaymentUnavailable when Paystack could not be reached or refused
     */
    public function chargeAuthorization(string $reference, int $amount, string $email, string $code): void
    {
        try {
            $response = $this->http()->post('/transaction/charge_authorization', ['reference' => $reference, 'amount' => $amount, 'email' => $email, 'authorization_code' => $code, 'currency' => 'NGN']);
        } catch (Throwable $e) {
            throw new PaymentUnavailable('Could not reach Paystack: '.$e->getMessage(), 0, $e);
        }

        if (! $response->successful() || ! $response->json('status')) {
            throw new PaymentUnavailable('Paystack refused the charge: '.($response->json('message') ?? $response->status()));
        }
    }

    /**
     * Sends a customer's money back to the card or bank it came from. Paystack may take days to finish;
     * we only need to know it accepted the refund. $amount is in kobo.
     *
     * @throws PaymentUnavailable when Paystack could not be reached or refused (we try again later)
     */
    public function refund(string $reference, int $amount): void
    {
        try {
            $response = $this->http()->post('/refund', ['transaction' => $reference, 'amount' => $amount, 'currency' => 'NGN']);
        } catch (Throwable $e) {
            throw new PaymentUnavailable('Could not reach Paystack: '.$e->getMessage(), 0, $e);
        }

        if (! $response->successful() || ! $response->json('status') || $response->json('data.status') === 'failed') {
            throw new PaymentUnavailable('Paystack did not accept the refund: '.($response->json('message') ?? $response->status()));
        }
    }

    /** Paystack signs every notification: HMAC-SHA512 of the raw body with our secret key. */
    public function validSignature(string $body, ?string $signature): bool
    {
        $secret = (string) config('services.paystack.secret_key');
        if ($secret === '' || ! $signature) {
            return false;
        }

        return hash_equals(hash_hmac('sha512', $body, $secret), $signature);
    }
}
