<?php

namespace App\Support;

use App\Services\Payments\Paystack;

/** How bookings and packages take money: like Buy now, but with their own admin switch. */
class BookingPay
{
    public static function viaPaystack(): bool
    {
        return config('rezlify.payments.provider') !== 'vfd'
            && config('rezlify.payments.site_payouts') === 'paystack'
            && AppSettings::get('bookings_paystack') === 'on'
            && Paystack::enabled();
    }

    public static function open(): bool
    {
        return self::viaPaystack() || BankPayments::on();
    }

    /** Paystack's charge taken from the artisan, on what the customer will pay ($paid, in kobo). */
    public static function processorFee(int $paid, int $most): int
    {
        return self::viaPaystack() && AppSettings::get('bookings_fee_payer') === 'artisan'
            // Rounded up to whole naira, so the lines the artisan sees add up.
            ? max(0, min((int) ceil(BuyNow::paystackCharge($paid) / 100) * 100, $most))
            : 0;
    }
}
