<?php

namespace App\Support;

/**
 * The packs of room a photographer can buy for one project. Sizes and prices are settings an admin can change
 * without a release (AppSettings, group "Gallery packs"). A pack holds that many pictures for the months below.
 */
class GalleryPacks
{
    private const KEYS = ['small', 'medium', 'large'];

    /** @return list<array{key: string, photos: int, price: int, months: int}> price is in naira */
    public static function all(): array
    {
        $months = (int) AppSettings::get('gallery_pack_months');

        return collect(self::KEYS)
            ->map(fn (string $key) => [
                'key' => $key,
                'photos' => (int) AppSettings::get("gallery_pack_{$key}_photos"),
                'price' => (int) AppSettings::get("gallery_pack_{$key}_price"),
                'months' => $months,
            ])
            ->filter(fn (array $p) => $p['photos'] > 0 && $p['price'] > 0)
            ->values()
            ->all();
    }

    /** @return array{key: string, photos: int, price: int, months: int}|null */
    public static function find(string $key): ?array
    {
        return collect(self::all())->firstWhere('key', $key);
    }

    public static function freePhotos(): int
    {
        return (int) AppSettings::get('gallery_free_photos');
    }
}
