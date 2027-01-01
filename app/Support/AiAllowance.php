<?php

namespace App\Support;

use App\Models\AiTopUp;
use App\Services\Payments\Paystack;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Free AI tries run out each day. A person may then pay for more: those are spent only when no free one is left,
 * and last 24 hours from payment. The price and how many it buys are admin settings.
 */
class AiAllowance
{
    public const FEATURES = [
        'site_build' => 'AI website builds',
        'site_fill' => 'AI website writing',
        'event_fill' => 'AI event and form fills',
        'listing_photo' => 'AI fill from a photo',
        'listing_improve' => 'AI ad improvements',
        'book' => 'AI books',
        'video' => 'AI video scripts',
        'rezai' => 'Rezlify AI website builds',
    ];

    /** Rezlify AI has its own price: writing a whole website costs far more than the other tries. */
    public static function price(string $feature = ''): int
    {
        return (int) AppSettings::get($feature === 'rezai' ? 'rezai_price_naira' : 'ai_topup_price_naira');
    }

    public static function pack(string $feature = ''): int
    {
        return (int) AppSettings::get($feature === 'rezai' ? 'rezai_price_uses' : 'ai_topup_uses');
    }

    /** Extra tries can be bought: the admin set a price and card payments are on. */
    public static function onSale(string $feature = ''): bool
    {
        return self::price($feature) > 0 && Paystack::enabled();
    }

    /** Paid tries still unused. */
    public static function left(string $userId, string $feature): int
    {
        return (int) self::live($userId, $feature)->sum(DB::raw('uses - used'));
    }

    /**
     * Stops a request that has no free try left today and nothing bought.
     * For limits counted by the rate limiter.
     */
    public static function gate(string $userId, string $feature, string $rateKey, int $limit, string $message): void
    {
        if (! RateLimiter::tooManyAttempts($rateKey, $limit) || self::left($userId, $feature) > 0) {
            return;
        }
        self::offer($feature, $message);
        abort(429, $message);
    }

    /** Counts one try: a free one while today has any, otherwise a paid one. True when a paid one was used. */
    public static function count(string $userId, string $feature, string $rateKey, int $limit): bool
    {
        if (! RateLimiter::tooManyAttempts($rateKey, $limit)) {
            RateLimiter::hit($rateKey, 86_400);

            return false;
        }
        self::spend($userId, $feature);

        return true;
    }

    public static function spend(string $userId, string $feature): void
    {
        $spent = DB::transaction(function () use ($userId, $feature) {
            $pack = self::live($userId, $feature)->whereColumn('used', '<', 'uses')->orderBy('expires_at')->lockForUpdate()->first();
            $pack?->increment('used');

            return $pack !== null;
        });
        abort_unless($spent, 429, "You've used your extra tries. Please try again.");
    }

    /** A paid try that produced nothing is returned. */
    public static function giveBack(string $userId, string $feature): void
    {
        DB::transaction(function () use ($userId, $feature) {
            self::live($userId, $feature)->where('used', '>', 0)->orderBy('expires_at')->lockForUpdate()->first()?->decrement('used');
        });
    }

    /**
     * When extra tries are on sale, the refusal also says what they cost.
     * The status and words stay the same as without them.
     */
    public static function offer(string $feature, string $message, int $status = 429, ?string $field = null): void
    {
        if (! self::onSale($feature)) {
            return;
        }
        $body = ['message' => $message, 'top_up' => ['feature' => $feature, 'uses' => self::pack($feature), 'price' => self::price($feature)]];
        if ($field !== null) {
            $body['errors'] = [$field => [$message]];
        }

        throw new HttpResponseException(response()->json($body, $status));
    }

    private static function live(string $userId, string $feature)
    {
        return AiTopUp::query()->where('user_id', $userId)->where('feature', $feature)
            ->where('status', AiTopUp::PAID)->where('expires_at', '>', now());
    }
}
