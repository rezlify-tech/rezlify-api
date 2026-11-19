<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Reviews after a completed artisan booking. They share the reviews table with Buy now orders,
 * so they count towards the owner's rating; booking_id and shop_id mark them as service reviews.
 * Customers can add photos of the finished work.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('reviews', function (Blueprint $table) {
            $table->char('order_id', 26)->nullable()->change();
            $table->foreignUlid('booking_id')->nullable()->unique()->after('order_id')->constrained()->cascadeOnDelete();
            $table->foreignId('shop_id')->nullable()->after('booking_id')->constrained()->nullOnDelete();
            $table->index(['shop_id', 'created_at']);
        });

        Schema::create('review_photos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('review_id')->constrained()->cascadeOnDelete();
            $table->string('path');
            $table->unsignedSmallInteger('width')->nullable();
            $table->unsignedSmallInteger('height')->nullable();
            $table->unsignedTinyInteger('sort_order')->default(0);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('review_photos');
        Schema::table('reviews', function (Blueprint $table) {
            $table->dropIndex(['shop_id', 'created_at']);
            $table->dropConstrainedForeignId('shop_id');
            $table->dropConstrainedForeignId('booking_id');
        });
    }
};
