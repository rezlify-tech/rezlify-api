<?php

namespace App\Support;

use App\Models\Site;
use App\Models\SiteOrder;

/**
 * Who pays Paystack's card charge on a website order, and how much to add when it is the customer.
 * Paystack's local charge is 1.5% plus 100 naira (the 100 is waived under 2,500 naira), at most 2,000 naira.
 * All amounts are kobo, in whole numbers, so the website and the API always agree.
 */
class CardFee
{
    public const BUSINESS = 'business';

    public const CUSTOMER = 'customer';

    /** The business's choice. A website that never chose is shown as the business paying, and settles by the admin setting. */
    public static function payer(Site $site): string
    {
        $chosen = $site->getAttribute('card_fee_payer');

        return in_array($chosen, [self::BUSINESS, self::CUSTOMER], true) ? $chosen : self::BUSINESS;
    }

    /**
     * What to add so that after Paystack takes its charge, $net is left.
     * 1.5% = 15/1000, so the charge on c is (15c + 99)/1000 rounded up, plus the flat 10,000 kobo from 250,000 up.
     */
    public static function surcharge(int $net): int
    {
        if ($net <= 0) {
            return 0;
        }

        $cap = 200_000;
        $gross = intdiv($net * 1000 + 984, 985);          // net / 0.985, rounded up
        if ($gross < 250_000) {
            return $gross - $net;
        }

        $gross = intdiv(($net + 10_000) * 1000 + 984, 985); // with the flat 100 naira
        $fee = $gross - $net;

        return min($fee, $cap);
    }

    /** What the customer owes the card fee on: the goods and any delivery fee paid online. */
    public static function surchargeFor(SiteOrder $order): int
    {
        $site = $order->site;
        if (! $site || $site->getAttribute('card_fee_payer') !== self::CUSTOMER) {
            return 0;
        }

        return self::surcharge((int) $order->subtotal + ($order->delivery_fee_online ? (int) $order->delivery_fee : 0));
    }
}
