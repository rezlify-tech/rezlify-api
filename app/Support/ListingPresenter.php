<?php

namespace App\Support;

use App\Models\Listing;

/**
 * Turns a listing's raw specs into what buyers see: short highlights for cards
 * and labelled rows for the item page. Private fields (like IMEI) never leave the API.
 */
class ListingPresenter
{
    /** Spec keys that are only for checks, never shown publicly. */
    public const PRIVATE_KEYS = ['imei'];

    /** @return array<int, string> e.g. ["256GB", "Battery 88%"] */
    public static function highlights(Listing $listing, int $limit = 3): array
    {
        $specs = $listing->specs ?? [];
        $out = [];

        foreach ($listing->category->fields as $field) {
            $value = $specs[$field->key] ?? null;
            if ($value === null || $value === '' || $field->type === 'boolean' || in_array($field->key, self::PRIVATE_KEYS, true)) {
                continue;
            }
            if (in_array($field->key, ['brand', 'model', 'colour', 'description', 'isbn', 'author', 'edition', 'material', 'size'], true)) {
                continue; // too long or not useful on a small card
            }
            $out[] = self::format($field->key, (string) $value);
            if (count($out) >= $limit) {
                break;
            }
        }

        return $out;
    }

    /** @return array<int, array{label: string, value: string}> */
    public static function specRows(Listing $listing): array
    {
        $specs = $listing->specs ?? [];
        $rows = [];

        foreach ($listing->category->fields as $field) {
            $value = $specs[$field->key] ?? null;
            if ($value === null || $value === '' || in_array($field->key, self::PRIVATE_KEYS, true)) {
                continue;
            }
            $rows[] = [
                'label' => trim(preg_replace('/\s*\(.*\)$/', '', $field->label)),
                'value' => $field->type === 'boolean' ? ($value === 'yes' || $value === true || $value === '1' ? 'Yes' : 'No') : self::format($field->key, (string) $value, false),
            ];
        }

        return $rows;
    }

    private static function format(string $key, string $value, bool $short = true): string
    {
        return match ($key) {
            'battery_health' => $short ? "Battery {$value}%" : "{$value}%",
            'capacity_kva' => "{$value}kVA",
            'screen_size' => $short ? "{$value}\"" : "{$value} inches",
            'wattage' => "{$value}W",
            'length_inches' => "{$value} inches",
            default => $value,
        };
    }
}
