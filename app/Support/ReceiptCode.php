<?php

namespace App\Support;

use App\Models\Booking;
use App\Models\Order;

/**
 * The code printed on a receipt (and in its QR): the reference plus a signature only Rezlify
 * can make, e.g. RZK-7KQ2M9-H4QX8MZT for a booking or RZ-7KQ2M9-H4QX8MZT for a Buy now order.
 * Anyone can check it at /verify; a made-up or edited code fails.
 */
class ReceiptCode
{
    private const ALPHABET = '23456789ABCDEFGHJKLMNPQRSTUVWXYZ';

    private const CHARS = '[2-9A-HJ-NP-Z]';

    private const SIG_LENGTH = 8;

    public static function forBooking(Booking $booking): string
    {
        return $booking->reference.'-'.self::sign('booking', $booking->reference);
    }

    public static function forOrder(Order $order): string
    {
        return $order->reference.'-'.self::sign('order', $order->reference);
    }

    /** The public page that checks this code. */
    public static function url(string $code): string
    {
        return config('rezlify.web_url').'/verify/'.$code;
    }

    /**
     * The booking or order a code belongs to, or null when the code isn't real.
     */
    public static function find(string $code): Booking|Order|null
    {
        $code = strtoupper(trim($code));
        $sig = self::CHARS.'{'.self::SIG_LENGTH.'}';

        if (preg_match('/^(RZK-'.self::CHARS.'{6})-('.$sig.')$/', $code, $m)) {
            return hash_equals(self::sign('booking', $m[1]), $m[2])
                ? Booking::query()->with(['shop.city', 'shop.state', 'customer'])->where('reference', $m[1])->first()
                : null;
        }

        $prefix = preg_quote(strtoupper((string) config('rezlify.order_prefix', 'RZ')), '/');
        if (preg_match('/^('.$prefix.'-'.self::CHARS.'{6})-('.$sig.')$/', $code, $m)) {
            return hash_equals(self::sign('order', $m[1]), $m[2])
                ? Order::query()->with(['listing.shop', 'listing.city', 'listing.state', 'buyer', 'seller'])->where('reference', $m[1])->first()
                : null;
        }

        return null;
    }

    private static function sign(string $kind, string $reference): string
    {
        $bytes = hash_hmac('sha256', "receipt:{$kind}:{$reference}", (string) config('app.key'), true);
        $out = '';
        for ($i = 0; $i < self::SIG_LENGTH; $i++) {
            $out .= self::ALPHABET[ord($bytes[$i]) % 32];
        }

        return $out;
    }
}
