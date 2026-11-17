<?php

namespace App\Support;

use App\Models\User;
use App\Notifications\RezlifyEmail;
use Illuminate\Support\Facades\Cache;

/**
 * Confirming an email address with a 6-digit code (also sent as a one-tap link).
 * The code lasts 30 minutes, allows 5 wrong tries, and only the newest code works.
 */
class EmailVerification
{
    public const MINUTES = 30;

    public const MAX_TRIES = 5;

    private static function key(User $user): string
    {
        return "email-code:{$user->id}";
    }

    private static function hash(string $code, User $user): string
    {
        return hash_hmac('sha256', $code.'|'.$user->id.'|'.$user->email, (string) config('app.key'));
    }

    /** Make a new code and email it. */
    public static function send(User $user): void
    {
        $code = str_pad((string) random_int(0, 999_999), 6, '0', STR_PAD_LEFT);
        Cache::put(self::key($user), ['hash' => self::hash($code, $user), 'tries' => 0], now()->addMinutes(self::MINUTES));

        $user->notify(new RezlifyEmail(
            'verify_email',
            "{$code} is your Rezlify code",
            'Confirm your email',
            [
                'Enter this code on Rezlify to confirm your email address:',
                "**{$code}**",
                'It works for '.self::MINUTES.' minutes. If you didn\'t sign up, ignore this email.',
            ],
            'Confirm my email',
            '/verify-email?'.http_build_query(['code' => $code]),
        ));
    }

    /** @return true|string true when confirmed, otherwise the reason it didn't work */
    public static function check(User $user, string $code): bool|string
    {
        $saved = Cache::get(self::key($user));
        if (! $saved) {
            return 'This code has expired. Send a new one.';
        }
        if ($saved['tries'] >= self::MAX_TRIES) {
            return 'Too many wrong codes. Send a new one.';
        }

        if (! hash_equals($saved['hash'], self::hash($code, $user))) {
            $saved['tries']++;
            Cache::put(self::key($user), $saved, now()->addMinutes(self::MINUTES));
            $left = self::MAX_TRIES - $saved['tries'];

            return $left > 0 ? "That code isn't right. {$left} ".($left === 1 ? 'try' : 'tries').' left.' : 'Too many wrong codes. Send a new one.';
        }

        Cache::forget(self::key($user));
        $user->forceFill(['email_verified_at' => now()])->save();

        return true;
    }
}
