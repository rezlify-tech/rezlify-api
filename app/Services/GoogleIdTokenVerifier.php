<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Checks a "Sign in with Google" ID token with Google before we trust it.
 * Uses Google's tokeninfo endpoint, which validates the signature for us.
 */
class GoogleIdTokenVerifier
{
    private const TOKENINFO_URL = 'https://oauth2.googleapis.com/tokeninfo';

    private const ISSUERS = ['accounts.google.com', 'https://accounts.google.com'];

    /**
     * @return array{sub: string, email: string, name: string, picture: ?string}
     *
     * @throws RuntimeException when the token is invalid, expired, for another app, or the email isn't verified.
     */
    public function verify(string $idToken): array
    {
        $clientId = config('services.google.client_id');
        if (! $clientId) {
            throw new RuntimeException('Google sign-in is not configured.');
        }

        $response = Http::timeout(8)->retry(2, 200)->get(self::TOKENINFO_URL, ['id_token' => $idToken]);

        if (! $response->ok()) {
            throw new RuntimeException('Google could not verify this sign-in.');
        }

        $claims = $response->json();

        if (($claims['aud'] ?? null) !== $clientId) {
            throw new RuntimeException('This Google sign-in was not made for Rezlify.');
        }

        if (! in_array($claims['iss'] ?? null, self::ISSUERS, true)) {
            throw new RuntimeException('Unexpected Google token issuer.');
        }

        if ((int) ($claims['exp'] ?? 0) < now()->timestamp) {
            throw new RuntimeException('This Google sign-in has expired. Please try again.');
        }

        $emailVerified = filter_var($claims['email_verified'] ?? false, FILTER_VALIDATE_BOOLEAN);
        if (empty($claims['email']) || ! $emailVerified) {
            throw new RuntimeException('Your Google email address is not verified.');
        }

        return [
            'sub' => (string) $claims['sub'],
            'email' => strtolower($claims['email']),
            'name' => $claims['name'] ?? $claims['given_name'] ?? strstr($claims['email'], '@', true),
            'picture' => $claims['picture'] ?? null,
        ];
    }
}
