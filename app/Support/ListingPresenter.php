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
            if (in_array($field->key, ['brand', 'model', 'colour', 'description', 'isbn', 'author', 'edition', 'material', 'compatible_with', 'game_title', 'mount', 'course_code', 'institution', 'year', 'type'], true)) {
                continue; // too long or not useful on a small card
            }
            // Property: fees are in the costs table, and a bare number needs its word on a card.
            if (in_array($field->key, [...Property::FEES, 'landmark', 'poster'], true)) {
                continue;
            }
            $out[] = match ($field->key) {
                'bedrooms' => "{$value} bed",
                'bathrooms' => "{$value} bath",
                'toilets' => "{$value} toilet".($value === '1' ? '' : 's'),
                default => self::format($field->key, (string) $value),
            };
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
            if ($value === null || $value === '' || in_array($field->key, [...self::PRIVATE_KEYS, ...Property::FEES], true)) {
                continue;
            }
            // Sizes show every system: "43 (UK 9 · US 10)".
            $chart = SizeChart::chartFor($listing->category->slug, $field->key);
            $rows[] = [
                'label' => trim(preg_replace('/\s*\(.*\)$/', '', $field->label)),
                'value' => match (true) {
                    $chart !== null => SizeChart::describe($chart, (string) $value),
                    $field->type === 'boolean' => $value === 'yes' || $value === true || $value === '1' ? 'Yes' : 'No',
                    // "2027-03-01" → "1 Mar 2027"
                    $field->type === 'date' => (\DateTimeImmutable::createFromFormat('!Y-m-d', (string) $value) ?: null)?->format('j M Y') ?? (string) $value,
                    default => self::format($field->key, (string) $value, false),
                },
            ];
        }

        return $rows;
    }

    private static function format(string $key, string $value, bool $short = true): string
    {
        // Units only for plain numbers (older ads may have a number where there's now a choice like "13-14\"").
        if (! is_numeric($value)) {
            return match ($key) {
                'size', 'shoe_size' => $short ? "Size {$value}" : $value,
                default => $value,
            };
        }

        return match ($key) {
            'shoe_size' => $short ? "Size {$value}" : $value,
            'size' => $short ? "Size {$value}" : $value,
            'battery_health' => $short ? "Battery {$value}%" : "{$value}%",
            'capacity_kva' => "{$value}kVA",
            'screen_size' => $short ? "{$value}\"" : "{$value} inches",
            'wattage' => "{$value}W",
            'length_inches', 'thickness_inches' => "{$value} inches",
            'capacity_litres' => "{$value} litres",
            'capacity_kg' => "{$value}kg",
            'battery_ah' => "{$value}Ah",
            'controllers' => $short ? "{$value} controller".($value === '1' ? '' : 's') : $value,
            default => $value,
        };
    }
}
