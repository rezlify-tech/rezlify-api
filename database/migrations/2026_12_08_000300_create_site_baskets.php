<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A visitor's basket on a business website. No account is needed: the visitor's browser holds a random
 * token and the basket is found by it. Prices are never stored here; they are read from the product at
 * the time the basket is shown, so a price change shows up straight away. The price is fixed only when
 * an order is made from the basket.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('site_baskets', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('site_id')->constrained()->cascadeOnDelete();
            $table->string('token', 64)->unique();
            $table->timestamp('expires_at')->index();
            $table->timestamps();
        });

        Schema::create('site_basket_items', function (Blueprint $table) {
            $table->id();
            $table->foreignUlid('site_basket_id')->constrained('site_baskets')->cascadeOnDelete();
            $table->foreignId('site_product_id')->constrained('site_products')->cascadeOnDelete();
            $table->foreignId('site_product_variant_id')->nullable()->constrained('site_product_variants')->cascadeOnDelete();
            $table->decimal('quantity', 10, 3);
            $table->timestamps();

            // One line per product and variant; the basket code merges repeats of a product without a variant.
            $table->unique(['site_basket_id', 'site_product_id', 'site_product_variant_id'], 'basket_line_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('site_basket_items');
        Schema::dropIfExists('site_baskets');
    }
};
