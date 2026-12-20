<?php

namespace App\Services\Identity;

use App\Models\User;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Paystack for the seller ID check: the bank list, the name on a bank account, and Validate Customer
 * (BVN and bank account checked together; Paystack answers later by webhook).
 * Paystack cannot match a face, so the selfie is only ever looked at by our team.
 */
class PaystackProvider implements IdentityProvider
{
    private function http(): PendingRequest
    {
        return Http::baseUrl(rtrim((string) config('services.paystack.base_url'), '/'))
            ->withToken((string) config('services.paystack.secret_key'))
            ->acceptJson()
            ->timeout(20)
            ->connectTimeout(8);
    }

    public function verifyWithSelfie(string $type, string $number, string $selfieBase64): IdentityResult
    {
        throw new ProviderUnavailable('Paystack checks the BVN together with the bank account: use the combined check.');
    }

    public function liveness(string $selfieBase64): LivenessResult
    {
        throw new ProviderUnavailable('Paystack cannot check a selfie.');
    }

    public function banks(): array
    {
        $banks = [];
        $next = null;

        for ($page = 0; $page < 6; $page++) {
            $query = ['country' => 'nigeria', 'currency' => 'NGN', 'perPage' => 100, 'use_cursor' => 'true'] + ($next ? ['next' => $next] : []);
            $response = $this->send(fn () => $this->http()->get('/bank', $query));
            if (! $response->ok()) {
                throw new ProviderUnavailable('Paystack banks failed with HTTP '.$response->status());
            }

            foreach ((array) $response->json('data', []) as $b) {
                if (($b['active'] ?? true) === false || ! empty($b['is_deleted'])) {
                    continue;
                }
                $banks[] = ['code' => (string) ($b['code'] ?? ''), 'name' => (string) ($b['name'] ?? '')];
            }

            $next = $response->json('meta.next');
            if (! $next) {
                break;
            }
        }

        return collect($banks)
            ->filter(fn ($b) => $b['code'] !== '' && $b['name'] !== '')
            ->unique('code')
            ->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE)
            ->values()
            ->all();
    }

    public function accountName(string $bankCode, string $accountNumber): ?string
    {
        $response = $this->send(fn () => $this->http()->get('/bank/resolve', ['account_number' => $accountNumber, 'bank_code' => $bankCode]));

        if (in_array($response->status(), [400, 404, 422], true)) {
            return null;
        }
        if (! $response->ok()) {
            throw new ProviderUnavailable('Paystack account lookup failed with HTTP '.$response->status());
        }

        $name = trim((string) $response->json('data.account_name'));

        return $name !== '' ? $name : null;
    }

    /**
     * Makes the Paystack customer and asks it to check the BVN against the bank account (the answer comes by webhook).
     *
     * @return array{code: string, error: ?string, already: bool} error is Paystack's own reason when it would not start the check;
     *                                                              already means this person was validated before with the same details, so no new answer will come
     *
     * @throws ProviderUnavailable
     */
    public function startValidation(User $me, string $firstName, string $lastName, string $bvn, string $bankCode, string $accountNumber): array
    {
        $email = (string) ($me->email ?: strtolower((string) $me->id).'@users.rezlify.com');

        $made = $this->send(fn () => $this->http()->post('/customer', ['email' => $email, 'first_name' => $firstName, 'last_name' => $lastName]));
        $code = (string) $made->json('data.customer_code', '');
        if ($code === '') {
            // Already a Paystack customer.
            $found = $this->send(fn () => $this->http()->get('/customer/'.rawurlencode($email)));
            $code = (string) $found->json('data.customer_code', '');
        }
        if ($code === '') {
            throw new ProviderUnavailable('Paystack would not make the customer: HTTP '.$made->status());
        }

        $response = $this->send(fn () => $this->http()->post("/customer/{$code}/identification", [
            'country' => 'NG',
            'type' => 'bank_account',
            'account_number' => $accountNumber,
            'bvn' => $bvn,
            'bank_code' => $bankCode,
            'first_name' => $firstName,
            'last_name' => $lastName,
        ]));

        if (in_array($response->status(), [200, 202], true) && $response->json('status')) {
            return ['code' => $code, 'error' => null, 'already' => false];
        }
        if ($response->status() >= 500 || $response->status() === 429) {
            throw new ProviderUnavailable('Paystack validation failed with HTTP '.$response->status());
        }

        $message = (string) ($response->json('message') ?: 'The check could not be started.');
        if (stripos($message, 'already validated') !== false) {
            return ['code' => $code, 'error' => null, 'already' => true];
        }

        return ['code' => $code, 'error' => $message, 'already' => false];
    }

    /** The first and last name Paystack holds for the customer (set to the name on the BVN once validated). */
    public function customerNames(string $code): ?array
    {
        $response = $this->send(fn () => $this->http()->get('/customer/'.rawurlencode($code)));
        if (! $response->ok()) {
            return null;
        }

        $first = trim((string) $response->json('data.first_name'));
        $last = trim((string) $response->json('data.last_name'));

        return $first !== '' && $last !== '' ? ['first' => $first, 'last' => $last, 'identified' => (bool) $response->json('data.identified', false)] : null;
    }

    private function send(callable $call): Response
    {
        try {
            return $call();
        } catch (Throwable $e) {
            throw new ProviderUnavailable('Paystack unreachable: '.$e->getMessage(), 0, $e);
        }
    }
}
