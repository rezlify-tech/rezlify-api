<?php

namespace App\Support;

use App\Models\PageView;
use App\Models\User;
use Carbon\CarbonImmutable;

/**
 * The admin's list of visitors: one row per browser (the random id kept in its cookie), with the
 * person's name if they ever signed in on that browser. No IP addresses are kept, so anyone who
 * never signed in stays anonymous.
 */
class VisitorReport
{
    public const PER_PAGE = 30;

    /** @return array{total: int, page: int, perPage: int, visitors: list<array<string, mixed>>} */
    public static function list(string $period, string $site, bool $signedOnly, string $q, int $page = 1, ?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now('Africa/Lagos');
        $from = AnalyticsReport::window($period, $now)['from']->utc();
        $page = max(1, $page);

        $base = PageView::query()->where('viewed_at', '>=', $from)
            ->when(in_array($site, ['main', 'studio'], true), fn ($x) => $x->where('host', $site));

        if ($signedOnly) {
            $base->whereIn('visitor_id', PageView::query()->whereNotNull('user_id')->select('visitor_id'));
        }

        $q = trim(str_replace(['%', '_', '\\'], '', $q));
        if ($q !== '') {
            $like = '%'.mb_strtolower($q).'%';
            $userIds = User::withTrashed()
                ->where(fn ($w) => $w->whereRaw('lower(name) like ?', [$like])->orWhereRaw('lower(email) like ?', [$like]))
                ->limit(50)->pluck('id');
            $base->where(fn ($w) => $w
                ->whereIn('visitor_id', PageView::query()->whereIn('user_id', $userIds)->select('visitor_id'))
                ->orWhere('visitor_id', 'like', mb_strtolower($q).'%'));
        }

        $total = (clone $base)->distinct()->count('visitor_id');

        $rows = (clone $base)
            ->selectRaw('visitor_id, count(*) as views, min(viewed_at) as first_at, max(viewed_at) as last_at, max(device) as device, max(country) as country, max(referrer) as referrer')
            ->groupBy('visitor_id')->orderByDesc('last_at')->forPage($page, self::PER_PAGE)->get();

        $ids = $rows->pluck('visitor_id')->all();
        $people = self::people($ids);

        $last = PageView::query()->whereIn('visitor_id', $ids)->where('viewed_at', '>=', $from)
            ->orderByDesc('viewed_at')->limit(3000)->get(['visitor_id', 'host', 'section', 'path'])->unique('visitor_id')->keyBy('visitor_id');

        return [
            'total' => $total,
            'page' => $page,
            'perPage' => self::PER_PAGE,
            'visitors' => $rows->map(fn ($r) => [
                'id' => $r->visitor_id,
                'user' => $people[$r->visitor_id] ?? null,
                'views' => (int) $r->views,
                'firstAt' => self::iso($r->first_at),
                'lastAt' => self::iso($r->last_at),
                'device' => $r->device ?: null,
                'country' => $r->country ?: null,
                'referrer' => $r->referrer ?: null,
                'lastPage' => ($p = $last->get($r->visitor_id)) ? ['host' => $p->host, 'section' => $p->section, 'path' => $p->path] : null,
            ])->all(),
        ];
    }

    /** @return array<string, mixed>|null */
    public static function detail(string $visitor): ?array
    {
        $rows = PageView::query()->where('visitor_id', $visitor)->orderByDesc('viewed_at')->limit(300)->get();
        if ($rows->isEmpty()) {
            return null;
        }

        $all = PageView::query()->where('visitor_id', $visitor);

        return [
            'id' => $visitor,
            'user' => self::people([$visitor])[$visitor] ?? null,
            'views' => (clone $all)->count(),
            'firstAt' => self::iso((clone $all)->min('viewed_at')),
            'lastAt' => self::iso($rows->first()->viewed_at),
            'device' => $rows->pluck('device')->filter()->first(),
            'country' => $rows->pluck('country')->filter()->first(),
            'referrer' => $rows->pluck('referrer')->filter()->last(),
            'pages' => $rows->map(fn ($r) => [
                'at' => self::iso($r->viewed_at), 'host' => $r->host, 'section' => $r->section, 'path' => $r->path,
            ])->all(),
        ];
    }

    /**
     * Who each browser belongs to: anyone who signed in on it, at any time.
     *
     * @param  list<string>  $visitorIds
     * @return array<string, array{id: string, name: string, email: string}>
     */
    private static function people(array $visitorIds): array
    {
        if (! $visitorIds) {
            return [];
        }
        $map = PageView::query()->whereIn('visitor_id', $visitorIds)->whereNotNull('user_id')
            ->selectRaw('visitor_id, max(user_id) as user_id')->groupBy('visitor_id')->pluck('user_id', 'visitor_id');
        $users = User::withTrashed()->whereIn('id', $map->values()->all())->get(['id', 'name', 'email'])->keyBy('id');

        $out = [];
        foreach ($map as $visitor => $userId) {
            if ($u = $users->get($userId)) {
                $out[$visitor] = ['id' => (string) $u->id, 'name' => (string) $u->name, 'email' => (string) $u->email];
            }
        }

        return $out;
    }

    private static function iso(mixed $value): ?string
    {
        return $value ? CarbonImmutable::parse($value, 'UTC')->toIso8601String() : null;
    }
}
