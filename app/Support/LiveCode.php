<?php

namespace App\Support;

use App\Models\EventRegistration;

/**
 * The changing code on a live ticket: "RZL.{row}.{window}.{signature}". It names the row, never the ticket code,
 * so nobody holding a screenshot can open the ticket from it. The phone makes the codes with the same secret.
 */
class LiveCode
{
    public const EVERY = 15;

    public static function secret(EventRegistration $ticket): string
    {
        return hash_hmac('sha256', "live-ticket|{$ticket->id}|{$ticket->code}", (string) config('app.key'));
    }

    public static function window(): int
    {
        return intdiv(now()->getTimestamp(), self::EVERY);
    }

    public static function text(EventRegistration $ticket, int $window): string
    {
        return "RZL.{$ticket->id}.{$window}.".self::sign($ticket, $window);
    }

    /** @return array{id: int, window: int, sig: string}|null */
    public static function read(string $text): ?array
    {
        return preg_match('/^RZL\.(\d{1,12})\.(\d{1,12})\.([0-9a-f]{12})$/i', $text, $m)
            ? ['id' => (int) $m[1], 'window' => (int) $m[2], 'sig' => strtolower($m[3])]
            : null;
    }

    public static function genuine(EventRegistration $ticket, array $read): bool
    {
        return hash_equals(self::sign($ticket, $read['window']), $read['sig']);
    }

    /** On screen now, or a moment ago. An older one is a picture. */
    public static function fresh(int $window): bool
    {
        return abs(self::window() - $window) <= 1;
    }

    private static function sign(EventRegistration $ticket, int $window): string
    {
        return substr(hash_hmac('sha256', (string) $window, self::secret($ticket)), 0, 12);
    }
}
