<?php

namespace App\Support;

/**
 * "Buy now", booking and package payments go through the bank provider (PAYMENT_PROVIDER).
 * They are open with VFD, and on a developer's computer with the pretend bank. A server on the
 * internet never uses the pretend bank: these payments stay closed there until VFD is set.
 * Paystack payments (tickets, shop checkout, books and so on) don't depend on this.
 */
class BankPayments
{
    public static function on(): bool
    {
        return config('rezlify.payments.provider') === 'vfd' || app()->environment('local', 'testing');
    }
}
