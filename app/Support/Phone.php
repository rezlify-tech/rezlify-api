<?php

namespace App\Support;

class Phone
{
    /**
     * Normalise a Nigerian mobile number to +234XXXXXXXXXX.
     * Accepts 0803 123 4567, 08031234567, 2348031234567, +234 803 123 4567.
     * Returns null when it isn't a valid Nigerian mobile number.
     */
    public static function normalize(?string $input): ?string
    {
        if ($input === null || trim($input) === '') {
            return null;
        }

        $digits = preg_replace('/\D/', '', $input);

        if (str_starts_with($digits, '234')) {
            $digits = substr($digits, 3);
        } elseif (str_starts_with($digits, '0')) {
            $digits = substr($digits, 1);
        }

        // Nigerian mobile numbers: 10 digits after the country code, starting 70x, 80x, 81x, 90x, 91x.
        if (! preg_match('/^[789][01]\d{8}$/', $digits)) {
            return null;
        }

        return '+234'.$digits;
    }
}
