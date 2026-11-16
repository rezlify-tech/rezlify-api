<?php

namespace App\Services\Payments;

/** The outcome of sending money out (a payout or a refund). */
final class TransferResult
{
    public function __construct(
        public readonly string $status,          // successful | processing | failed
        public readonly ?string $providerReference = null,
        public readonly ?string $message = null,
    ) {}

    public function succeeded(): bool
    {
        return $this->status === 'successful';
    }

    public function failed(): bool
    {
        return $this->status === 'failed';
    }
}
