<?php

namespace App\Services\Artisans;

use App\Models\ArtisanStar;
use App\Models\Booking;
use App\Models\Shop;
use App\Support\Trades;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Stars and rankings for artisans.
 *
 * A star: a paid job released to the artisan without a refund (the customer confirmed, nobody
 * reported a problem in time, or staff decided for the artisan). The same customer gives the same
 * artisan at most one star a month, so friends can't farm stars with repeat bookings.
 *
 * Rankings: per trade, in a town, a state or all of Nigeria, for a month ("2026-11") or a
 * year ("2026"). Most stars first; on a tie, whoever got there first.
 */
class Rankings
{
    public const LEVELS = ['town', 'state', 'nigeria'];

    private const CACHE_MINUTES = 10;

    /** Give the artisan a star for this booking, if it earns one. Returns whether it did. */
    public function award(Booking $booking): bool
    {
        if ($booking->status !== Booking::COMPLETED || (int) $booking->refunded_amount > 0 || ! $booking->shop_id) {
            return false;
        }
        $at = CarbonImmutable::now('Africa/Lagos');
        $month = $at->format('Y-m');

        $given = DB::transaction(function () use ($booking, $at, $month) {
            $already = ArtisanStar::query()
                ->where('booking_id', $booking->id)
                ->orWhere(fn ($q) => $q->where('shop_id', $booking->shop_id)->where('customer_id', $booking->customer_id)->where('month', $month))
                ->lockForUpdate()
                ->exists();
            if ($already) {
                return false;
            }
            ArtisanStar::create([
                'shop_id' => $booking->shop_id,
                'booking_id' => $booking->id,
                'customer_id' => $booking->customer_id,
                'trade' => $booking->trade,
                'month' => $month,
                'year' => (int) $at->format('Y'),
            ]);
            Shop::whereKey($booking->shop_id)->increment('stars_count');

            return true;
        });

        if ($given) {
            // New stars show in rankings straight away.
            Cache::forever('rankings:version', (int) Cache::get('rankings:version', 0) + 1);
        }

        return $given;
    }

    /** "2026-11", "2026", or null for this month. Returns [kind, value] or null if it isn't valid. */
    public static function period(?string $value): ?array
    {
        $now = CarbonImmutable::now('Africa/Lagos');
        if ($value === null || $value === '' || $value === 'month') {
            return ['month', $now->format('Y-m')];
        }
        if ($value === 'year') {
            return ['year', $now->format('Y')];
        }
        if (preg_match('/^(20\d\d)-(0[1-9]|1[0-2])$/', $value) && $value <= $now->format('Y-m')) {
            return ['month', $value];
        }
        if (preg_match('/^20\d\d$/', $value) && $value <= $now->format('Y')) {
            return ['year', $value];
        }

        return null;
    }

    /** "November 2026" / "2026". */
    public static function periodLabel(array $period): string
    {
        return $period[0] === 'month'
            ? CarbonImmutable::createFromFormat('Y-m-d', $period[1].'-01', 'Africa/Lagos')->format('F Y')
            : $period[1];
    }

    /**
     * The whole order for one trade, place and period: [{shop_id, stars}], best first.
     * $placeId is the city id for 'town', the state id for 'state', null for 'nigeria'.
     *
     * @return Collection<int, array{shop_id: int, stars: int}>
     */
    public function order(string $trade, string $level, ?int $placeId, array $period): Collection
    {
        $version = (int) Cache::get('rankings:version', 0);
        $key = "rankings:v1:{$version}:{$trade}:{$level}:".($placeId ?? 'ng').":{$period[0]}:{$period[1]}";

        $rows = Cache::remember($key, now()->addMinutes(self::CACHE_MINUTES), function () use ($trade, $level, $placeId, $period) {
            return DB::table('artisan_stars')
                ->join('shops', 'shops.id', '=', 'artisan_stars.shop_id')
                ->where('artisan_stars.trade', $trade)
                ->where("artisan_stars.{$period[0]}", $period[0] === 'year' ? (int) $period[1] : $period[1])
                // Only artisans customers can see and book right now.
                ->whereIn('artisan_stars.shop_id', Shop::query()->live()->offersServices()->select('id'))
                ->when($level === 'town', fn ($q) => $q->where('shops.city_id', $placeId))
                ->when($level === 'state', fn ($q) => $q->where('shops.state_id', $placeId))
                ->groupBy('artisan_stars.shop_id')
                ->selectRaw('artisan_stars.shop_id AS shop_id, COUNT(*) AS stars, MAX(artisan_stars.created_at) AS reached_at')
                ->orderByDesc('stars')
                ->orderBy('reached_at')
                ->orderBy('artisan_stars.shop_id')
                ->get()
                ->map(fn ($r) => ['shop_id' => (int) $r->shop_id, 'stars' => (int) $r->stars])
                ->all();
        });

        return collect($rows);
    }

    /**
     * The leaders of every trade for one place and period: up to $perTrade artisans each, in the
     * trade directory's order. Trades nobody has a star in are left out.
     *
     * @return array<string, list<array{shop_id: int, stars: int}>> trade slug => leaders
     */
    public function leaders(string $level, ?int $placeId, array $period, int $perTrade = 3): array
    {
        $version = (int) Cache::get('rankings:version', 0);
        $key = "rankings:leaders:v1:{$version}:{$level}:".($placeId ?? 'ng').":{$period[0]}:{$period[1]}";

        $rows = Cache::remember($key, now()->addMinutes(self::CACHE_MINUTES), function () use ($level, $placeId, $period) {
            return DB::table('artisan_stars')
                ->join('shops', 'shops.id', '=', 'artisan_stars.shop_id')
                ->where("artisan_stars.{$period[0]}", $period[0] === 'year' ? (int) $period[1] : $period[1])
                ->whereIn('artisan_stars.shop_id', Shop::query()->live()->offersServices()->select('id'))
                ->when($level === 'town', fn ($q) => $q->where('shops.city_id', $placeId))
                ->when($level === 'state', fn ($q) => $q->where('shops.state_id', $placeId))
                ->groupBy('artisan_stars.trade', 'artisan_stars.shop_id')
                ->selectRaw('artisan_stars.trade AS trade, artisan_stars.shop_id AS shop_id, COUNT(*) AS stars, MAX(artisan_stars.created_at) AS reached_at')
                ->get()
                ->map(fn ($r) => ['trade' => $r->trade, 'shop_id' => (int) $r->shop_id, 'stars' => (int) $r->stars, 'reached_at' => (string) $r->reached_at])
                ->all();
        });

        $byTrade = collect($rows)->groupBy('trade');
        $out = [];
        foreach (Trades::slugs() as $trade) {
            if (! $byTrade->has($trade)) {
                continue;
            }
            $out[$trade] = $byTrade->get($trade)
                ->sort(fn ($a, $b) => [$b['stars'], $a['reached_at'], $a['shop_id']] <=> [$a['stars'], $b['reached_at'], $b['shop_id']])
                ->take($perTrade)
                ->map(fn ($r) => ['shop_id' => $r['shop_id'], 'stars' => $r['stars']])
                ->values()
                ->all();
        }

        return $out;
    }

    /**
     * Where a shop stands this month in its main trade: in its town, its state and Nigeria.
     * Only places where it has stars. Returns null for shops that aren't artisans.
     */
    public function standing(Shop $shop): ?array
    {
        if (! $shop->offersServices()) {
            return null;
        }
        $period = self::period(null);
        $places = [];
        foreach ([
            ['town', $shop->city_id, $shop->city?->name],
            ['state', $shop->state_id, $shop->state?->name],
            ['nigeria', null, 'Nigeria'],
        ] as [$level, $placeId, $name]) {
            if ($level !== 'nigeria' && $placeId === null) {
                continue;
            }
            $order = $this->order((string) $shop->trade, $level, $placeId, $period);
            $index = $order->search(fn ($row) => $row['shop_id'] === $shop->id);
            if ($index !== false) {
                $places[] = ['level' => $level, 'place' => $name, 'rank' => $index + 1, 'of' => $order->count()];
            }
        }
        $monthStars = ArtisanStar::where('shop_id', $shop->id)->where('trade', $shop->trade)->where('month', $period[1])->count();

        return [
            'stars' => (int) $shop->stars_count,
            'monthStars' => $monthStars,
            'period' => $period[1],
            'periodLabel' => self::periodLabel($period),
            'places' => $places,
        ];
    }
}
