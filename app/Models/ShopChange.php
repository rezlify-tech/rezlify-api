<?php

namespace App\Models;

use App\Enums\ShopStatus;
use App\Support\Trades;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * Changes to an approved business that staff check first. One pending set per business;
 * new requests are merged into it. What it can hold (the "changes" JSON):
 *   name                  "Ade Shoes Akure"
 *   location              { state_id, city_id, address, latitude, longitude }
 *   trades                { trade, extra_trades }
 *   storefront_photo_id   one of the business's photos
 *   cac                   { number, document_path }   (the document is on the private disk)
 */
class ShopChange extends Model
{
    public const PENDING = 'pending';

    public const APPROVED = 'approved';

    public const REJECTED = 'rejected';

    public const WITHDRAWN = 'withdrawn';

    protected $fillable = ['shop_id', 'status', 'changes', 'reason', 'submitted_at'];

    protected function casts(): array
    {
        return [
            'changes' => 'array',
            'submitted_at' => 'datetime',
            'reviewed_at' => 'datetime',
        ];
    }

    public function shop(): BelongsTo
    {
        return $this->belongsTo(Shop::class);
    }

    /**
     * Old and new side by side, for the owner and for staff:
     * [['field' => 'name', 'label' => 'Business name', 'from' => …, 'to' => …, 'fromPhoto'?, 'toPhoto'?], …]
     */
    public function describe(Shop $shop): array
    {
        $c = $this->requested();
        $out = [];

        if (isset($c['name'])) {
            $out[] = ['field' => 'name', 'label' => 'Business name', 'from' => $shop->name, 'to' => $c['name']];
        }

        if (isset($c['location'])) {
            $l = $c['location'];
            $city = City::with('state')->find($l['city_id'] ?? null);
            $out[] = [
                'field' => 'location',
                'label' => 'Address',
                'from' => self::place($shop->address, $shop->city?->name, $shop->state?->name),
                'to' => self::place($l['address'] ?? null, $city?->name, $city?->state?->name),
                'toPin' => isset($l['latitude'], $l['longitude']) ? ['lat' => $l['latitude'], 'lng' => $l['longitude']] : null,
            ];
        }

        if (isset($c['trades'])) {
            $names = fn (?string $main, array $extra) => collect([$main, ...$extra])->filter()->map(fn ($s) => Trades::find($s)['name'] ?? $s)->implode(', ');
            $out[] = [
                'field' => 'trades',
                'label' => 'Trades',
                'from' => $names($shop->trade, $shop->extra_trades ?? []) ?: 'None',
                'to' => $names($c['trades']['trade'] ?? null, $c['trades']['extra_trades'] ?? []),
            ];
        }

        if (isset($c['storefront_photo_id'])) {
            $current = $shop->photos->firstWhere('is_storefront', true);
            $next = $shop->photos->firstWhere('id', $c['storefront_photo_id']);
            $out[] = [
                'field' => 'storefront',
                'label' => $shop->trade !== null && empty($shop->categories) ? 'Workshop photo' : 'Storefront photo',
                'from' => $current ? 'Current photo' : 'None',
                'to' => $next ? 'New photo' : 'Photo removed',
                'fromPhoto' => $current?->url(),
                'toPhoto' => $next?->url(),
            ];
        }

        if (isset($c['cac'])) {
            $out[] = [
                'field' => 'cac',
                'label' => 'CAC registration',
                'from' => $shop->cac_number ?? 'None',
                'to' => $c['cac']['number'] ?? 'Removed',
                'hasDocument' => ! empty($c['cac']['document_path']),
            ];
        }

        return $out;
    }

    /**
     * Staff approved: put the changes on the business. Throws if something no longer fits
     * (the name was taken meanwhile, the photo was deleted), so staff can reject with a reason.
     */
    public function apply(Shop $shop): void
    {
        $c = $this->requested();

        if (isset($c['name'])) {
            $taken = Shop::query()
                ->whereRaw('lower(name) = ?', [mb_strtolower($c['name'])])
                ->whereIn('status', [ShopStatus::Pending, ShopStatus::Active])
                ->whereKeyNot($shop->id)
                ->exists();
            if ($taken) {
                throw new RuntimeException('Another business now uses that name. Reject it and ask them for another.');
            }
            // The page address (slug) stays the same, so links people shared keep working.
            $shop->name = $c['name'];
        }

        if (isset($c['location'])) {
            $l = $c['location'];
            $shop->state_id = $l['state_id'];
            $shop->city_id = $l['city_id'];
            $shop->address = $l['address'];
            $shop->latitude = $l['latitude'] ?? null;
            $shop->longitude = $l['longitude'] ?? null;
        }

        if (isset($c['trades'])) {
            $shop->trade = $c['trades']['trade'];
            $shop->extra_trades = array_values($c['trades']['extra_trades'] ?? []);
        }

        if (isset($c['storefront_photo_id'])) {
            $photo = $shop->photos()->whereKey($c['storefront_photo_id'])->first();
            if (! $photo) {
                throw new RuntimeException('That photo was deleted. Reject it and ask them to choose again.');
            }
            $shop->photos()->update(['is_storefront' => false]);
            $photo->forceFill(['is_storefront' => true])->save();
        }

        if (isset($c['cac'])) {
            $number = $c['cac']['number'] ?? null;
            $doc = $c['cac']['document_path'] ?? null;
            if ($shop->cac_document_path && $shop->cac_document_path !== $doc) {
                Storage::disk('local')->delete($shop->cac_document_path);
            }
            $shop->cac_number = $number;
            $shop->cac_document_path = $number ? $doc : null;
            // A new certificate needs checking again before the badge comes back.
            $shop->cac_verified_at = null;
        }

        $shop->save();
    }

    /** Clean up a private CAC upload that won't be used (withdrawn, rejected, or replaced). */
    public function discardFiles(): void
    {
        $doc = $this->requested()['cac']['document_path'] ?? null;
        if ($doc) {
            Storage::disk('local')->delete($doc);
        }
    }

    /**
     * The requested changes. Read through getAttribute: inside the model, $this->changes is
     * Eloquent's own list of changed attributes, not this column.
     */
    public function requested(): array
    {
        return (array) ($this->getAttribute('changes') ?? []);
    }

    private static function place(?string $address, ?string $city, ?string $state): string
    {
        return collect([$address, $city, $state])->filter()->implode(', ');
    }
}
