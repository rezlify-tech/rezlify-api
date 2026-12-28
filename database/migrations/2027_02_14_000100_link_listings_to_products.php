<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** A marketplace ad made from one of the seller's products. The two share one stock. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('listings', function (Blueprint $table) {
            $table->unsignedBigInteger('site_product_id')->nullable()->index();
            // The product photos the ad's photos were copied from, so they are only copied again when they change.
            $table->json('source_photos')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('listings', fn (Blueprint $table) => $table->dropColumn(['site_product_id', 'source_photos']));
    }
};
