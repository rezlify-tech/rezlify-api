<?php

namespace App\Support;

use App\Models\Order;
use App\Services\Payments\Paystack;

/**
 * How "Buy now" takes money. With the admin switch on, buyers pay on Paystack, Rezlify holds the money
 * and sellers are paid by Paystack Transfers. Otherwise it needs the bank provider (see BankPayments).
 */
class BuyNow
{
    /** Paystack needs both directions: taking money and paying sellers. */
    public static function viaPaystack(): bool
    {
        return config('rezlify.payments.provider') !== 'vfd'
            && config('rezlify.payments.site_payouts') === 'paystack'
            && AppSettings::get('buy_now_paystack') === 'on'
            && Paystack::enabled();
    }

    public static function open(): bool
    {
        return self::viaPaystack() || BankPayments::on();
    }

    /** Paystack's local charge: 1.5% plus 100 naira (waived under 2,500 naira), at most 2,000 naira. In kobo. */
    public static function paystackCharge(int $amount): int
    {
        $fee = intdiv($amount * 15 + 999, 1000) + ($amount >= 250_000 ? 10_000 : 0);

        return min($fee, 200_000);
    }

    /** The order's money split, fixed when it is placed. */
    public static function amounts(int $itemAmount): array
    {
        $amounts = Order::amountsFor($itemAmount);
        $charge = self::viaPaystack() && AppSettings::get('buy_now_fee_payer') === 'seller'
            ? min(self::paystackCharge($itemAmount), $amounts['seller_amount'])
            : 0;

        return ['processor_fee' => $charge, 'seller_amount' => $amounts['seller_amount'] - $charge] + $amounts;
    }
}
