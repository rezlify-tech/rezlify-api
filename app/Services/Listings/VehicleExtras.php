<?php

namespace App\Services\Listings;

use App\Models\Listing;

/** What a vehicle or part ad carries besides the usual: a number to show, and which vehicles a part fits. */
class VehicleExtras
{
    public static function save(Listing $listing, array $data): void
    {
        if (array_key_exists('contact_phone', $data)) {
            $listing->forceFill(['contact_phone' => $data['contact_phone']])->save();
        }
        $particular = ($listing->specs['fit'] ?? null) === 'A particular vehicle';
        // An update that doesn't mention the vehicles (a product edit) keeps the ones already there.
        if ($particular && ! array_key_exists('fits', $data)) {
            return;
        }
        $listing->fits()->delete();
        foreach ($particular ? (array) $data['fits'] : [] as $fit) {
            $from = isset($fit['from']) ? (int) $fit['from'] : null;
            $to = isset($fit['to']) ? (int) $fit['to'] : null;
            if ($from && $to && $from > $to) {
                [$from, $to] = [$to, $from];
            }
            $listing->fits()->create(['make' => trim($fit['make']), 'model' => trim((string) ($fit['model'] ?? '')) ?: null, 'year_from' => $from, 'year_to' => $to]);
        }
    }
}
