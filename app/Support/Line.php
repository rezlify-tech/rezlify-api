<?php

namespace App\Support;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

/**
 * The waiting line for busy sales. Each visitor is given a time, not a place to keep asking about: their phone
 * counts down on its own and the server hears from them again only when it is their turn. A signed "turn" proves it.
 * One clock is shared by every event, because they share one server.
 */
class Line
{
    /** How long a turn can be used once it has arrived. */
    public const GOOD_FOR_SECONDS = 900;

    public static function perMinute(): int
    {
        return (int) AppSettings::get('event_line_per_minute');
    }

    /** How many may walk straight in before anyone has to wait. */
    public static function atOnce(int $perMinute): int
    {
        return max(30, intdiv($perMinute, 2));
    }

    /** Takes the next turn. */
    public static function take(string $slug): array
    {
        $rate = self::perMinute();
        $now = self::now();
        $admit = $now;
        if ($rate > 0) {
            $every = (int) ceil(60000 / $rate);
            $head = self::atOnce($rate) * $every;
            $admit = DB::transaction(function () use ($now, $every, $head) {
                $row = DB::table('event_line')->where('id', 1)->lockForUpdate()->first();
                if (! $row) {
                    DB::table('event_line')->insertOrIgnore(['id' => 1, 'next_at' => 0]);
                }
                $at = max((int) ($row->next_at ?? 0), $now);
                DB::table('event_line')->where('id', 1)->update(['next_at' => $at + $every]);

                return max($now, $at - $head);
            });
        }

        return self::describe(self::turn($slug, $admit), $admit, $rate);
    }

    public static function turn(string $slug, ?int $admit = null): string
    {
        $admit ??= self::now();
        $once = Str::lower(Str::random(12));

        return "{$admit}.{$once}.".self::sign($slug, $admit, $once);
    }

    /** @return array{admit: int, once: string}|null */
    public static function read(string $slug, string $turn): ?array
    {
        if (! preg_match('/^(\d{1,15})\.([a-z0-9]{12})\.([0-9a-f]{32})$/', $turn, $m) || ! hash_equals(self::sign($slug, (int) $m[1], $m[2]), $m[3])) {
            return null;
        }

        return ['admit' => (int) $m[1], 'once' => $m[2]];
    }

    /** Null when this booking may go ahead; otherwise the answer that puts them in the line. */
    public static function guard(Request $request, string $slug): ?JsonResponse
    {
        $rate = self::perMinute();
        if ($rate <= 0) {
            return null;
        }

        $given = is_string($request->input('turn')) ? $request->input('turn') : '';
        $mine = self::read($slug, $given);
        $now = self::now();
        if ($mine && $now <= $mine['admit'] + self::GOOD_FOR_SECONDS * 1000) {
            // A few seconds' grace for a phone that is slightly ahead.
            if ($now < $mine['admit'] - 3000) {
                return self::wait(self::describe($given, $mine['admit'], $rate));
            }
            // One turn is good for a few tries: a mistyped number, a dropped network. Not for a flood.
            if (RateLimiter::attempt('line-turn:'.$mine['once'], 10, fn () => true, self::GOOD_FOR_SECONDS)) {
                return null;
            }
        }

        // No turn to use. Walk straight in if nobody is waiting; this also counts anyone who skips the page.
        $next = self::take($slug);

        return $next['wait_seconds'] === 0 ? null : self::wait($next);
    }

    private static function wait(array $turn): JsonResponse
    {
        return response()->json(['message' => 'Many people are booking right now. You are in the line.', 'line' => $turn], 429);
    }

    private static function describe(string $turn, int $admit, int $rate): array
    {
        return ['turn' => $turn, 'wait_seconds' => (int) max(0, ceil(($admit - self::now()) / 1000)), 'per_minute' => $rate];
    }

    private static function sign(string $slug, int $admit, string $once): string
    {
        return substr(hash_hmac('sha256', "line|{$slug}|{$admit}|{$once}", (string) config('app.key')), 0, 32);
    }

    private static function now(): int
    {
        return (int) now()->getPreciseTimestamp(3);
    }
}
