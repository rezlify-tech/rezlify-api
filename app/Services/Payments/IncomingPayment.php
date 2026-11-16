<?php

namespace App\Services\Payments;

/** Money that arrived for a collection, as confirmed by the provider. */
final class IncomingPayment
{
    public function __construct(
        public readonly string $reference,  // the collection reference (matches payments.provider_reference)
        public readonly int $amount,        // kobo actually received
        public readonly array $raw = [],
    ) {}
}
