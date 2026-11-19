<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\City;
use App\Models\Shop;
use App\Models\State;
use App\Support\Trades;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

/**
 * GET /api/artisans?trade=barber&lat=&lng=   or   &state=ondo&city=akure   &page=
 *
 * Approved artisans for a trade (main or extra), closest first.
 *   - Where the customer is: their device location (lat/lng) if they shared it, otherwise the
 *     centre of the town they picked. With only a state, everyone in that state, newest first.
 *   - Where the artisan is: the pin on their workshop, otherwise the centre of their town.
 *   - Artisans who only come to customers show only when the customer is inside their travel
 *     distance. Others show if they're within reach (MAX_KM), since the customer can go to them.
 */
class ArtisanController extends Controller
{
    /** How far we look when we know where the customer is. */
    public const MAX_KM = 150;

    private const PER_PAGE = 20;

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'trade' => ['required', 'string', 'in:'.implode(',', Trades::slugs())],
            'lat' => ['nullable', 'numeric', 'between:4,14', 'required_with:lng'],
            'lng' => ['nullable', 'numeric', 'between:2.5,15', 'required_with:lat'],
            'state' => ['nullable', 'string', 'max:40'],
            'city' => ['nullable', 'string', 'max:80'],
            'page' => ['nullable', 'integer', 'min:1', 'max:100'],
            // Only people who work online (from anywhere in Nigeria).
            'online' => ['nullable', 'boolean'],
        ]);
        $onlineOnly = (bool) ($data['online'] ?? false);

        $trade = Trades::find($data['trade']);
        $state = ! empty($data['state']) ? State::where('slug', $data['state'])->first() : null;
        $city = $state && ! empty($data['city'])
            ? City::where('state_id', $state->id)->where('slug', $data['city'])->first()
            : null;

        // Where the customer is, and how we know.
        $origin = null;
        $from = 'none';
        if (isset($data['lat'], $data['lng'])) {
            $origin = [(float) $data['lat'], (float) $data['lng']];
            $from = 'device';
        } elseif ($city && $city->latitude !== null) {
            $origin = [$city->latitude, $city->longitude];
            $from = 'town';
        }

        $query = Shop::query()
            ->live()
            ->offersServices()
            ->where(fn ($q) => $q->where('trade', $trade['slug'])
                // Stored as a JSON list of slugs; slugs are plain a-z and hyphens.
                ->orWhere('extra_trades', 'like', '%"'.$trade['slug'].'"%'))
            ->with(['photos', 'city', 'state', 'user', 'portfolio.photos']);

        // Stored as a JSON list of modes, e.g. ["online","walk_in"].
        $online = fn ($q) => $q->where('service_modes', 'like', '%"online"%');

        if ($onlineOnly) {
            // Anyone in Nigeria who works online; distance only helps the order.
            $query->where($online);
        } elseif ($origin) {
            // A rough box around the customer first, so we only measure nearby artisans.
            // People who work online show wherever they are.
            $dLat = self::MAX_KM / 111;
            $dLng = self::MAX_KM / (111 * max(cos(deg2rad($origin[0])), 0.2));
            $query->where(function ($q) use ($origin, $dLat, $dLng, $online) {
                $q->whereBetween('latitude', [$origin[0] - $dLat, $origin[0] + $dLat])
                    ->whereBetween('longitude', [$origin[1] - $dLng, $origin[1] + $dLng])
                    ->orWhere(fn ($n) => $n->whereNull('latitude')->whereHas('city', fn ($c) => $c
                        ->whereBetween('latitude', [$origin[0] - $dLat, $origin[0] + $dLat])
                        ->whereBetween('longitude', [$origin[1] - $dLng, $origin[1] + $dLng])))
                    ->orWhere($online);
            });
        } elseif ($state) {
            $query->where(fn ($q) => $q->where('state_id', $state->id)->orWhere($online));
        }

        $artisans = $query->limit(500)->get()
            ->map(fn (Shop $s) => $this->measure($s, $origin, $onlineOnly))
            ->filter(fn ($row) => $row['show'])
            ->values();

        // Near the customer: closest first, and people who only work online after everyone local.
        // Elsewhere: most stars (happy paid jobs) first, then newest.
        $artisans = $origin && ! $onlineOnly
            ? $artisans->sortBy(fn ($row) => [$row['localOnly'] ? 0 : ($row['km'] !== null && $row['km'] <= self::MAX_KM ? 0 : 1), $row['km'] ?? PHP_INT_MAX])->values()
            : $artisans->sortBy([
                fn ($a, $b) => (int) $b['shop']->stars_count <=> (int) $a['shop']->stars_count,
                fn ($a, $b) => ($b['shop']->approved_at?->timestamp ?? 0) <=> ($a['shop']->approved_at?->timestamp ?? 0),
            ])->values();

        $page = (int) ($data['page'] ?? 1);
        $total = $artisans->count();

        return response()->json([
            'data' => $this->present($artisans->forPage($page, self::PER_PAGE)),
            'meta' => [
                'trade' => ['slug' => $trade['slug'], 'name' => $trade['name'], 'groupName' => $trade['groupName'], 'side' => $trade['side']],
                'online' => $onlineOnly,
                'from' => $from,
                'state' => $state?->name,
                'city' => $city?->name,
                'total' => $total,
                'page' => $page,
                'lastPage' => max(1, (int) ceil($total / self::PER_PAGE)),
            ],
        ]);
    }

    /** Distance to the customer and whether this artisan should show for them. */
    private function measure(Shop $shop, ?array $origin, bool $onlineOnly = false): array
    {
        $point = $shop->latitude !== null
            ? [$shop->latitude, $shop->longitude]
            : ($shop->city?->latitude !== null ? [$shop->city->latitude, $shop->city->longitude] : null);

        $km = $origin && $point ? self::distanceKm($origin, $point) : null;
        $modes = $shop->service_modes ?? [];
        $goesOut = in_array('home', $modes, true);
        $onlyGoesOut = $modes === ['home'];
        $comesToYou = $goesOut && $km !== null && $km <= (int) $shop->travel_km;
        $worksOnline = in_array('online', $modes, true);

        $show = match (true) {
            $origin === null, $onlineOnly => true,
            $worksOnline => true,                 // online work reaches anyone, however far
            $km === null => false,                // we can't tell where they are
            $onlyGoesOut => $comesToYou,          // home service only: must reach the customer
            default => $km <= self::MAX_KM,
        };

        return [
            'shop' => $shop,
            'km' => $km,
            'comesToYou' => $origin ? $comesToYou : null,
            'show' => $show,
            // Works in person only (sorted with the nearby crowd, never pushed back for being "online").
            'localOnly' => ! $worksOnline,
        ];
    }

    /** Straight-line distance in km between two [lat, lng] points. */
    public static function distanceKm(array $a, array $b): float
    {
        $rad = M_PI / 180;
        $dLat = ($b[0] - $a[0]) * $rad;
        $dLng = ($b[1] - $a[1]) * $rad;
        $h = sin($dLat / 2) ** 2 + cos($a[0] * $rad) * cos($b[0] * $rad) * sin($dLng / 2) ** 2;

        return 6371 * 2 * asin(min(1, sqrt($h)));
    }

    private function present(Collection $rows): array
    {
        return $rows->map(function (array $row) {
            /** @var Shop $s */
            $s = $row['shop'];
            $details = $s->artisanDetails();
            $cover = $s->photos->firstWhere('is_cover', true) ?? $s->photos->first();
            $owner = $s->user;

            return [
                'slug' => $s->slug,
                'name' => $s->name,
                'trade' => $details['trade'],
                'extraTrades' => $details['extraTrades'],
                'modes' => $details['modes'],
                'travelKm' => $details['travelKm'],
                'yearsExperience' => $details['yearsExperience'],
                'distanceKm' => $row['km'] !== null ? round($row['km'], 1) : null,
                'comesToYou' => $row['comesToYou'],
                'worksOnline' => in_array('online', $details['modes'] ?? [], true),
                'city' => $s->city?->name,
                'state' => $s->state?->name,
                'coverUrl' => $cover?->url(),
                // A peek at their best work: the first photo of their first three projects.
                'workPhotos' => $s->portfolio->take(3)->map(fn ($p) => $p->photos->first()?->url())->filter()->values(),
                'projectsCount' => $s->portfolio->count(),
                'isCacVerified' => $s->cac_verified_at !== null,
                // Paid jobs customers were happy with (see App\Services\Artisans\Rankings).
                'stars' => (int) $s->stars_count,
                'owner' => [
                    'name' => $owner->name,
                    'avatarUrl' => $owner->avatar_url,
                    'isVerified' => $owner->isVerified(),
                    'ratingAvg' => (float) $owner->rating_avg,
                    'ratingCount' => (int) $owner->rating_count,
                ],
            ];
        })->values()->all();
    }
}
