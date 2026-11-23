<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Cart orders: several products from one store, one payment held in escrow, one delivery,
 * one confirmation. orders.listing_id stays the first product (so every screen that shows
 * "the item" keeps working); the full list is in order_items.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->unsignedSmallInteger('item_count')->default(1)->after('quantity');
        });

        Schema::create('order_items', function (Blueprint $table) {
            $table->id();
            $table->foreignUlid('order_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('listing_id')->constrained()->restrictOnDelete();
            $table->unsignedInteger('quantity');
            $table->unsignedBigInteger('unit_price');   // kobo, the price when ordered
            $table->string('title', 160);               // the title when ordered
            $table->timestamps();

            $table->unique(['order_id', 'listing_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('order_items');
        Schema::table('orders', function (Blueprint $table) {
            $table->dropColumn('item_count');
        });
    }
};
