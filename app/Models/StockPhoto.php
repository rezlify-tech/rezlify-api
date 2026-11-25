<?php

namespace App\Models;

use App\Support\ImageStore;
use App\Support\Trades;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

/**
 * A stock photo for websites, chosen by staff for a trade (plumber), a whole group (home repairs)
 * or any business. Templates use them until the owner adds photos of their own; owners can also
 * pick one in the photo picker.
 */
class StockPhoto extends Model
{
    protected $fillable = ['path', 'width', 'height', 'trade', 'group', 'alt', 'credit', 'sort', 'active'];

    protected function casts(): array
    {
        return ['active' => 'boolean', 'width' => 'integer', 'height' => 'integer', 'sort' => 'integer'];
    }

    public function url(): ?string
    {
        return ImageStore::url($this->path);
    }

    public function scopeActive(Builder $q): Builder
    {
        return $q->where('active', true);
    }

    /**
     * The best photos for a business: its own trades first, then their groups, then the general
     * ones. Cached for a few minutes (public pages ask on every visit).
     *
     * @return Collection<int, array{id:int, url:string|null, alt:string|null}>
     */
    public static function forShop(Shop $shop, int $limit = 24): Collection
    {
        $trades = array_values(array_filter([$shop->trade, ...($shop->extra_trades ?? [])]));
        $groups = array_values(array_unique(array_filter(array_map(fn ($t) => Trades::find($t)['group'] ?? null, $trades))));
        // Plain arrays in the cache: the cache won't rebuild objects (it only allows plain data back),
        // so a cached Collection would come back broken.
        $key = 'stock-photos-v2:'.Cache::get('stock-photos-version', 1).':'.md5(implode(',', $trades).'|'.$limit);
        $cached = Cache::get($key);
        if (is_array($cached)) {
            return collect($cached);
        }

        $list = (function () use ($trades, $groups, $limit) {
            $rank = fn (self $p) => match (true) {
                $p->trade !== null && in_array($p->trade, $trades, true) => 0,
                $p->trade === null && $p->group !== null && in_array($p->group, $groups, true) => 1,
                default => 2,
            };

            return self::active()
                ->where(fn ($q) => $q->whereIn('trade', $trades ?: ['-'])
                    ->orWhere(fn ($q) => $q->whereNull('trade')->whereIn('group', $groups ?: ['-']))
                    ->orWhere(fn ($q) => $q->whereNull('trade')->whereNull('group')))
                ->orderBy('sort')->orderBy('id')
                ->limit($limit * 3)
                ->get()
                ->sortBy(fn (self $p) => [$rank($p), $p->sort, $p->id])
                ->take($limit)
                ->map(fn (self $p) => ['id' => $p->id, 'url' => $p->url(), 'alt' => $p->alt])
                ->values()
                ->all();
        })();
        Cache::put($key, $list, now()->addMinutes(10));

        return collect($list);
    }

    /** Clears the cached lists after staff change the library. */
    public static function forget(): void
    {
        // The keys depend on each business's trades, so bump a version instead of finding them all.
        Cache::forever('stock-photos-version', ((int) Cache::get('stock-photos-version', 1)) + 1);
    }
}
