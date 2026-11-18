<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A business is now either a shop (sells items, like before) or an artisan (offers a service:
 * barber, tailor, plumber…). Artisans have a main trade, up to 2 more, the ways they work
 * (come to you / you come to them / drop off), how far they travel, and years of experience.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('shops', function (Blueprint $table) {
            $table->string('kind', 20)->default('shop')->after('name');
            $table->string('trade', 40)->nullable()->after('kind');
            $table->json('extra_trades')->nullable()->after('trade');
            $table->json('service_modes')->nullable()->after('extra_trades');
            $table->unsignedSmallInteger('travel_km')->nullable()->after('service_modes');
            $table->unsignedTinyInteger('years_experience')->nullable()->after('travel_km');

            $table->index(['kind', 'trade', 'status']);
        });
    }

    public function down(): void
    {
        Schema::table('shops', function (Blueprint $table) {
            $table->dropIndex(['kind', 'trade', 'status']);
            $table->dropColumn(['kind', 'trade', 'extra_trades', 'service_modes', 'travel_km', 'years_experience']);
        });
    }
};
