<?php

namespace App\Support;

use App\Models\Booking;

/**
 * The code printed on a receipt (and in its QR): the reference plus a signature only Rezlify
 * can make, e.g. RZK-7KQ2M9-H4QX8MZT. Anyone can check it at /verify; a made-up or edited
 * code fails. Built so order receipts can use the same scheme later with their own prefix.
 */
class ReceiptCode
{
    private const ALPHABET = '23456789ABCDEFGHJKLMNPQRSTUVWXYZ';

    private const SIG_LENGTH = 8;

    public static function forBooking(Booking $booking): string
    {
        return $booking->reference.'-'.self::sign('booking', $booking->reference);
    }

    /** The public page that checks this code. */
    public static function url(string $code): string
    {
        return config('rezlify.web_url').'/verify/'.$code;
    }

    /**
     * The booking a code belongs to, or null when the code isn't real.
     */
    public static function booking(string $code): ?Booking
    {
        $code = strtoupper(trim($code));
        if (! preg_match('/^(RZK-[2-9A-HJ-NP-Z]{6})-([2-9A-HJ-NP-Z]{'.self::SIG_LENGTH.'})$/', $code, $m)) {
            return null;
        }
        if (! hash_equals(self::sign('booking', $m[1]), $m[2])) {
            return null;
        }

        return Booking::query()->with(['shop.city', 'shop.state', 'customer'])->where('reference', $m[1])->first();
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
