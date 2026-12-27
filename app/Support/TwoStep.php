<?php

namespace App\Support;

use App\Models\User;
use App\Notifications\RezlifyEmail;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * The second step at sign-in: a 6-digit code sent to the account's email. A code lasts 10 minutes and allows 5 wrong
 * tries. A challenge is the random ticket that stands for "the password was right" until the code is typed.
 */
class TwoStep
{
    public const MINUTES = 10;

    public const MAX_TRIES = 5;

    private const MAX_SENDS = 4;

    /** Start a challenge for this person and email them the code. */
    public static function start(User $user, string $purpose): string
    {
        $challenge = Str::random(48);
        self::send($user, $challenge, $purpose, 1);

        return $challenge;
    }

    /** A fresh code for the same challenge, a few times at most. */
    public static function resend(string $challenge, string $purpose): bool
    {
        $saved = Cache::get(self::key($challenge, $purpose));
        $user = $saved ? User::find($saved['user']) : null;
        if (! $user || $saved['sends'] >= self::MAX_SENDS) {
            return false;
        }
        self::send($user, $challenge, $purpose, $saved['sends'] + 1, $saved['tries']);

        return true;
    }

    /** @return User|string the person when the code is right, otherwise why it didn't work */
    public static function check(string $challenge, string $purpose, string $code): User|string
    {
        $key = self::key($challenge, $purpose);
        // One check at a time, so many guesses sent together still count one by one.
        return Cache::lock($key.':lock', 5)->block(3, function () use ($key, $code) {
            $saved = Cache::get($key);
            if (! $saved || $saved['until'] < now()->timestamp) {
                return 'This code has expired. Sign in again for a new one.';
            }
            if ($saved['tries'] >= self::MAX_TRIES) {
                return 'Too many wrong codes. Sign in again for a new one.';
            }
            if (! hash_equals($saved['hash'], self::hash($code, $saved['user']))) {
                $saved['tries']++;
                Cache::put($key, $saved, now()->addMinutes(self::MINUTES));
                $left = self::MAX_TRIES - $saved['tries'];

                return $left > 0 ? "That code isn't right. {$left} ".($left === 1 ? 'try' : 'tries').' left.' : 'Too many wrong codes. Sign in again for a new one.';
            }
            Cache::forget($key);

            return User::find($saved['user']) ?? 'This account is no longer here.';
        });
    }

    /** a***e@gmail.com */
    public static function masked(string $email): string
    {
        [$name, $host] = array_pad(explode('@', $email, 2), 2, '');

        return mb_substr($name, 0, 1).'***'.(mb_strlen($name) > 1 ? mb_substr($name, -1) : '').'@'.$host;
    }

    private static function send(User $user, string $challenge, string $purpose, int $sends, int $tries = 0): void
    {
        $code = str_pad((string) random_int(0, 999_999), 6, '0', STR_PAD_LEFT);
        Cache::put(self::key($challenge, $purpose), [
            'user' => $user->id, 'hash' => self::hash($code, $user->id), 'tries' => $tries, 'sends' => $sends, 'until' => now()->addMinutes(self::MINUTES)->timestamp,
        ], now()->addMinutes(self::MINUTES));

        $user->notify(new RezlifyEmail(
            'two_step',
            "{$code} is your Rezlify sign-in code",
            $purpose === 'login' ? 'Your sign-in code' : 'Your code',
            [
                $purpose === 'login' ? 'Enter this code to finish signing in:' : 'Enter this code to change your sign-in code setting:',
                "**{$code}**",
                'It works for '.self::MINUTES.' minutes. If this wasn\'t you, change your password now.',
            ],
        ));
    }

    private static function key(string $challenge, string $purpose): string
    {
        return 'two-step:'.$purpose.':'.hash('sha256', $challenge);
    }

    private static function hash(string $code, string $userId): string
    {
        return hash_hmac('sha256', $code.'|'.$userId, (string) config('app.key'));
    }
}
