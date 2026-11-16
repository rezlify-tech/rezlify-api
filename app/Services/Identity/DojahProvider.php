<?php

namespace App\Services\Identity;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Dojah (https://docs.dojah.io).
 * Set in .env: DOJAH_APP_ID, DOJAH_SECRET_KEY, DOJAH_BASE_URL
 * (https://sandbox.dojah.io while testing, https://api.dojah.io live).
 */
class DojahProvider implements IdentityProvider
{
    private function http(): PendingRequest
    {
        return Http::baseUrl(rtrim((string) config('services.dojah.base_url'), '/'))
            ->withHeaders([
                'AppId' => (string) config('services.dojah.app_id'),
                'Authorization' => (string) config('services.dojah.secret_key'),
                'Accept' => 'application/json',
            ])
            ->timeout(25)
            ->connectTimeout(8);
    }

    public function verifyWithSelfie(string $type, string $number, string $selfieBase64): IdentityResult
    {
        $path = $type === 'nin' ? '/api/v1/kyc/nin/verify' : '/api/v1/kyc/bvn/verify';

        $response = $this->send(fn () => $this->http()->post($path, [
            $type => $number,
            'selfie_image' => $selfieBase64,
        ]));

        // 400/404 with a message usually means "no record for this number".
        if (in_array($response->status(), [400, 404], true)) {
            return new IdentityResult(false, false, 0, null, null, null, null);
        }
        if (! $response->ok()) {
            throw new ProviderUnavailable('Dojah verify failed with HTTP '.$response->status());
        }

        $e = (array) $response->json('entity', []);
        $selfie = (array) ($e['selfie_verification'] ?? []);

        return new IdentityResult(
            found: ! empty($e),
            selfieMatched: (bool) ($selfie['match'] ?? false),
            selfieScore: (float) ($selfie['confidence_value'] ?? 0),
            firstName: $e['first_name'] ?? $e['firstname'] ?? null,
            middleName: $e['middle_name'] ?? $e['middlename'] ?? null,
            lastName: $e['last_name'] ?? $e['surname'] ?? $e['lastname'] ?? null,
            reference: $response->json('reference_id') ?? $e['reference'] ?? null,
        );
    }

    public function liveness(string $selfieBase64): LivenessResult
    {
        $response = $this->send(fn () => $this->http()->post('/api/v1/ml/liveness', ['image' => $selfieBase64]));

        // 400 usually means no usable face in the image.
        if ($response->status() === 400) {
            return new LivenessResult(false, false, 0);
        }
        if (! $response->ok()) {
            throw new ProviderUnavailable('Dojah liveness failed with HTTP '.$response->status());
        }

        // liveness_probability is 0–100 (Dojah: "liveness_check" is true above 50).
        return new LivenessResult(
            faceDetected: (bool) $response->json('entity.face.face_detected', true),
            passed: (bool) $response->json('entity.liveness.liveness_check', false),
            score: (float) $response->json('entity.liveness.liveness_probability', 0),
        );
    }

    public function banks(): array
    {
        $response = $this->send(fn () => $this->http()->get('/api/v1/general/banks'));
        if (! $response->ok()) {
            throw new ProviderUnavailable('Dojah banks failed with HTTP '.$response->status());
        }

        return collect((array) $response->json('entity', []))
            ->map(fn ($b) => ['code' => (string) ($b['code'] ?? ''), 'name' => (string) ($b['name'] ?? '')])
            ->filter(fn ($b) => $b['code'] !== '' && $b['name'] !== '')
            ->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE)
            ->values()
            ->all();
    }

    public function accountName(string $bankCode, string $accountNumber): ?string
    {
        $response = $this->send(fn () => $this->http()->get('/api/v1/general/account', [
            'bank_code' => $bankCode,
            'account_number' => $accountNumber,
        ]));

        if (in_array($response->status(), [400, 404], true)) {
            return null;
        }
        if (! $response->ok()) {
            throw new ProviderUnavailable('Dojah account lookup failed with HTTP '.$response->status());
        }

        $name = trim((string) $response->json('entity.account_name'));

        return $name !== '' ? $name : null;
    }

    private function send(callable $call): Response
    {
        try {
            return $call();
        } catch (Throwable $e) {
            throw new ProviderUnavailable('Dojah unreachable: '.$e->getMessage(), 0, $e);
        }
    }
}
