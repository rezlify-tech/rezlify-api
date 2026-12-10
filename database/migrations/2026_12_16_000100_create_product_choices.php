<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What a customer picks on top of an item's base price, for food and anything made to order.
 *
 * - A choice group is one question: "Protein", "Size", "Extras". It is required or optional, and takes one pick or many.
 * - A choice is one answer, with a price change (+₦1,500, or a negative one) and a sold-out switch.
 * - The basket line and the order line remember which choices were picked and the customer's note to the kitchen.
 *
 * Prices are in kobo. A price change can be negative, so it is a signed integer.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('site_product_choice_groups', function (Blueprint $table) {
            $table->id();
            $table->foreignId('site_product_id')->constrained('site_products')->cascadeOnDelete();
            $table->string('name', 60);
            $table->boolean('required')->default(false);
            $table->boolean('multiple')->default(false);
            $table->unsignedTinyInteger('min_picks')->default(0);
            // Null means no limit (only meaningful when several can be picked).
            $table->unsignedTinyInteger('max_picks')->nullable();
            $table->unsignedSmallInteger('position')->default(0);
            $table->timestamps();
        });

        Schema::create('site_product_choices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('site_product_choice_group_id')->constrained('site_product_choice_groups')->cascadeOnDelete();
            $table->string('name', 60);
            $table->bigInteger('price_delta')->default(0);
            $table->boolean('is_available')->default(true);
            $table->boolean('is_default')->default(false);
            $table->unsignedSmallInteger('position')->default(0);
            $table->timestamps();
        });

        Schema::table('site_basket_items', function (Blueprint $table) {
            // The picked choice ids, sorted, and the customer's note.
            $table->json('choices')->nullable();
            $table->string('note', 200)->nullable();
        });

        Schema::table('site_order_items', function (Blueprint $table) {
            // What was picked, copied as it was: [{group, name, delta}].
            $table->json('choices')->nullable();
            $table->string('note', 200)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('site_order_items', fn (Blueprint $table) => $table->dropColumn(['choices', 'note']));
        Schema::table('site_basket_items', fn (Blueprint $table) => $table->dropColumn(['choices', 'note']));
        Schema::dropIfExists('site_product_choices');
        Schema::dropIfExists('site_product_choice_groups');
    }
};
