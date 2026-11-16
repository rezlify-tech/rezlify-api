<?php

namespace App\Services\Payments;

use Carbon\CarbonInterface;

/** A one-time account the buyer pays into for one order. */
final class PaymentAccount
{
    public function __construct(
        public readonly string $reference,      // the provider's id for this collection
        public readonly string $accountNumber,
        public readonly string $bankName,
        public readonly string $accountName,
        public readonly CarbonInterface $expiresAt,
    ) {}
}
