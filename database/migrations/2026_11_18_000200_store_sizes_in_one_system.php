<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Sizes are now stored one way and shown in Nigerian, UK or US sizing as people prefer.
 * Ads posted with the first version ("EU 43", "UK 10 (M)") are moved to the stored form ("43", "10").
 */
return new class extends Migration
{
    public function up(): void
    {
        $categoryIds = DB::table('categories')
            ->whereIn('slug', ['mens-fashion', 'womens-fashion', 'kids-clothing-toys'])
            ->pluck('id');

        DB::table('listings')->whereIn('category_id', $categoryIds)->whereNotNull('specs')->orderBy('id')
            ->each(function ($row) {
                $specs = json_decode((string) $row->specs, true);
                if (! is_array($specs)) {
                    return;
                }
                $changed = false;

                if (isset($specs['shoe_size']) && preg_match('/^EU\s*(\d+\+?)$/i', (string) $specs['shoe_size'], $m)) {
                    $specs['shoe_size'] = $m[1];
                    $changed = true;
                }
                if (isset($specs['size']) && preg_match('/^UK\s*(\d+)/i', (string) $specs['size'], $m)) {
                    $specs['size'] = str_contains((string) $specs['size'], 'above') ? "{$m[1]}+" : $m[1];
                    $changed = true;
                }

                if ($changed) {
                    DB::table('listings')->where('id', $row->id)->update(['specs' => json_encode($specs)]);
                }
            });
    }

    public function down(): void
    {
        // Nothing to undo: the old labels aren't used any more.
    }
};
