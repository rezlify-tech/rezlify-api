<?php

namespace App\Services\Identity;

/** What the provider told us about a BVN/NIN check with a selfie. */
final class IdentityResult
{
    public function __construct(
        public readonly bool $found,          // the BVN/NIN exists
        public readonly bool $selfieMatched,  // the provider's own match decision
        public readonly float $selfieScore,   // 0–100 confidence
        public readonly ?string $firstName,
        public readonly ?string $middleName,
        public readonly ?string $lastName,
        public readonly ?string $reference,
    ) {}

    public function fullName(): string
    {
        return trim(implode(' ', array_filter([$this->firstName, $this->middleName, $this->lastName])));
    }
}
