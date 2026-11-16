<?php

namespace App\Services\Identity;

/**
 * Anything that can check a Nigerian BVN/NIN with a selfie and look up bank account names.
 * Dojah today; swap the driver in config/rezlify.php (verification.provider) to change.
 */
interface IdentityProvider
{
    /**
     * @param  'bvn'|'nin'  $type
     * @param  string  $selfieBase64  JPEG/PNG, base64 without the "data:" prefix
     *
     * @throws ProviderUnavailable when the provider can't be reached or errors
     */
    public function verifyWithSelfie(string $type, string $number, string $selfieBase64): IdentityResult;

    /**
     * Passive liveness on a single selfie: catches photos of photos and screens.
     *
     * @throws ProviderUnavailable
     */
    public function liveness(string $selfieBase64): LivenessResult;

    /**
     * Banks that can receive payouts, for the dropdown.
     *
     * @return array<int, array{code: string, name: string}>
     */
    public function banks(): array;

    /**
     * The name registered on a bank account, or null if the account doesn't exist.
     *
     * @throws ProviderUnavailable
     */
    public function accountName(string $bankCode, string $accountNumber): ?string;
}
