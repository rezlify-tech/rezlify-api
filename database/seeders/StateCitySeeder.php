<?php

namespace Database\Seeders;

use App\Models\City;
use App\Models\State;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * All 36 states + FCT with their towns and main city areas (about 1,100), from
 * database/data/towns.json: [state => [[town, latitude|null, longitude|null], …]].
 *
 * Safe to run any time (deploy runs it): it only adds towns that are missing and fills in
 * map points that are still empty. It never removes or renames a town, because ads,
 * profiles and businesses point at them.
 *
 * The website keeps the same list in src/lib/mock/locations.ts. Change both together.
 */
class StateCitySeeder extends Seeder
{
    public function run(): void
    {
        $data = json_decode((string) file_get_contents(database_path('data/towns.json')), true, flags: JSON_THROW_ON_ERROR);

        DB::transaction(function () use ($data) {
            foreach ($data as $stateName => $towns) {
                $state = State::firstOrCreate(['slug' => Str::slug($stateName)], ['name' => $stateName]);

                $existing = City::where('state_id', $state->id)->get()->keyBy('slug');
                $new = [];

                foreach ($towns as [$name, $lat, $lng]) {
                    $slug = Str::slug($name);
                    $city = $existing->get($slug);

                    if (! $city) {
                        $new[$slug] = ['state_id' => $state->id, 'name' => $name, 'slug' => $slug, 'latitude' => $lat, 'longitude' => $lng];
                    } elseif ($city->latitude === null && $lat !== null) {
                        $city->update(['latitude' => $lat, 'longitude' => $lng]);
                    }
                }

                if ($new) {
                    City::insert(array_values($new));
                }
            }
        });

        Cache::forget('catalog:locations:v3');
    }
}
