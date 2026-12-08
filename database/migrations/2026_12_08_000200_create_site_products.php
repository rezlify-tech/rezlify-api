<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Things a business sells on its own website: products with sizes, colours and units.
 *
 * - A product has a price and a unit (piece, kg, litre, plate…). Weights and volumes can be fractions, so
 *   quantities are decimals; the unit says the smallest step and the least a customer may buy.
 * - Options are what the customer picks (Size, Colour, anything else). Each option has values.
 * - A variant is one combination of values (Size M + Black) with its own stock and, if needed, its own price.
 *   A product with no options has no variants and keeps its stock on the product itself.
 *
 * Prices are in kobo, like everywhere else.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('site_products', function (Blueprint $table) {
            $table->id();
            $table->foreignUlid('site_id')->constrained()->cascadeOnDelete();
            $table->string('name', 120);
            $table->string('slug', 140);
            $table->text('description')->nullable();
            $table->unsignedBigInteger('price');
            // Shown crossed out beside the price ("was").
            $table->unsignedBigInteger('compare_at_price')->nullable();
            $table->string('unit', 20)->default('piece');
            $table->decimal('min_quantity', 10, 3)->default(1);
            $table->decimal('quantity_step', 10, 3)->default(1);
            $table->boolean('track_stock')->default(true);
            // Used when the product has no variants.
            $table->decimal('stock', 12, 3)->nullable();
            $table->json('photos')->nullable();
            $table->boolean('is_visible')->default(true);
            $table->unsignedSmallInteger('position')->default(0);
            $table->timestamps();

            $table->unique(['site_id', 'slug']);
            $table->index(['site_id', 'is_visible', 'position']);
        });

        Schema::create('site_product_options', function (Blueprint $table) {
            $table->id();
            $table->foreignId('site_product_id')->constrained('site_products')->cascadeOnDelete();
            $table->string('name', 40);
            // size | colour | text: colour values show a swatch, size values a chip.
            $table->string('kind', 10)->default('text');
            $table->unsignedSmallInteger('position')->default(0);
            $table->timestamps();
        });

        Schema::create('site_product_option_values', function (Blueprint $table) {
            $table->id();
            $table->foreignId('site_product_option_id')->constrained('site_product_options')->cascadeOnDelete();
            $table->string('label', 40);
            // A colour like #1B1B1B, for colour options.
            $table->string('swatch', 7)->nullable();
            $table->unsignedSmallInteger('position')->default(0);
            $table->timestamps();
        });

        Schema::create('site_product_variants', function (Blueprint $table) {
            $table->id();
            $table->foreignId('site_product_id')->constrained('site_products')->cascadeOnDelete();
            // The option value ids this variant is made of, sorted and joined: "12-31".
            $table->string('combination', 120);
            $table->json('value_ids');
            $table->string('sku', 40)->nullable();
            // Empty means the product's price.
            $table->unsignedBigInteger('price')->nullable();
            $table->decimal('stock', 12, 3)->nullable();
            $table->boolean('is_visible')->default(true);
            $table->timestamps();

            $table->unique(['site_product_id', 'combination']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('site_product_variants');
        Schema::dropIfExists('site_product_option_values');
        Schema::dropIfExists('site_product_options');
        Schema::dropIfExists('site_products');
    }
};
