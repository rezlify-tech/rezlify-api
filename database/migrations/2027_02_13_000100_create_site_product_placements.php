<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Which websites each product is on, so one product (with one price and one stock) can be on several.
 * The old site_products.site_id column is left as it was and is no longer read.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('site_product_placements', function (Blueprint $table) {
            $table->foreignUlid('site_id')->constrained()->cascadeOnDelete();
            $table->foreignId('site_product_id')->constrained('site_products')->cascadeOnDelete();
            // The product's place in that website's own order.
            $table->unsignedInteger('sort')->default(0);
            $table->primary(['site_id', 'site_product_id']);
            $table->index(['site_id', 'sort']);
        });

        DB::statement('INSERT INTO site_product_placements (site_id, site_product_id, sort) SELECT site_id, id, position FROM site_products WHERE site_id IS NOT NULL');

        // Addresses are now kept apart per website by the app.
        Schema::table('site_products', fn (Blueprint $table) => $table->dropUnique(['site_id', 'slug']));
    }

    public function down(): void
    {
        Schema::dropIfExists('site_product_placements');
    }
};
