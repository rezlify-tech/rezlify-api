<?php

namespace App\Services\Identity;

/**
 * A stand-in for local development and tests, so the whole flow works without Dojah keys.
 * Never used in production (see config/rezlify.php).
 *
 *   BVN/NIN ending 0000  → no record found
 *   BVN/NIN ending 1111  → selfie doesn't match
 *   anything else        → found, selfie matches; names are FAKE_FIRST / FAKE_LAST from .env,
 *                          or "Ada Okafor" by default
 *   liveness             → score from FAKE_LIVENESS_SCORE (default 95; set it low to test a failed check)
 *   account ending 9999  → name belongs to someone else
 *   account ending 0000  → account not found
 */
class FakeProvider implements IdentityProvider
{
    public function verifyWithSelfie(string $type, string $number, string $selfieBase64): IdentityResult
    {
        if (str_ends_with($number, '0000')) {
            return new IdentityResult(false, false, 0, null, null, null, null);
        }

        $matched = ! str_ends_with($number, '1111');

        return new IdentityResult(
            found: true,
            selfieMatched: $matched,
            selfieScore: $matched ? 93.5 : 21.0,
            firstName: (string) config('rezlify.verification.fake_first_name', 'Ada'),
            middleName: null,
            lastName: (string) config('rezlify.verification.fake_last_name', 'Okafor'),
            reference: 'fake-'.substr(sha1($number), 0, 12),
        );
    }

    public function liveness(string $selfieBase64): LivenessResult
    {
        $score = (float) config('rezlify.verification.fake_liveness_score', 95);

        return new LivenessResult(faceDetected: true, passed: $score > 50, score: $score);
    }

    public function banks(): array
    {
        return [
            ['code' => '044', 'name' => 'Access Bank'],
            ['code' => '023', 'name' => 'Citibank Nigeria'],
            ['code' => '050', 'name' => 'Ecobank Nigeria'],
            ['code' => '070', 'name' => 'Fidelity Bank'],
            ['code' => '011', 'name' => 'First Bank of Nigeria'],
            ['code' => '214', 'name' => 'First City Monument Bank'],
            ['code' => '058', 'name' => 'Guaranty Trust Bank'],
            ['code' => '50211', 'name' => 'Kuda Bank'],
            ['code' => '50515', 'name' => 'Moniepoint MFB'],
            ['code' => '999992', 'name' => 'OPay'],
            ['code' => '999991', 'name' => 'PalmPay'],
            ['code' => '076', 'name' => 'Polaris Bank'],
            ['code' => '221', 'name' => 'Stanbic IBTC Bank'],
            ['code' => '232', 'name' => 'Sterling Bank'],
            ['code' => '032', 'name' => 'Union Bank of Nigeria'],
            ['code' => '033', 'name' => 'United Bank for Africa'],
            ['code' => '566', 'name' => 'VFD Microfinance Bank'],
            ['code' => '035', 'name' => 'Wema Bank'],
            ['code' => '057', 'name' => 'Zenith Bank'],
        ];
    }

    public function accountName(string $bankCode, string $accountNumber): ?string
    {
        if (str_ends_with($accountNumber, '0000')) {
            return null;
        }
        if (str_ends_with($accountNumber, '9999')) {
            return 'CHUKWUEMEKA BELLO';
        }

        // Banks usually show SURNAME FIRSTNAME.
        return strtoupper(config('rezlify.verification.fake_last_name', 'Okafor').' '.config('rezlify.verification.fake_first_name', 'Ada'));
    }
}
