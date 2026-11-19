<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Stars for artisans: one for each paid job the customer was happy with (released without a refund).
 * Rankings count them per trade, by town, state and all of Nigeria, each month and each year.
 * A customer can give the same artisan at most one star a month, so stars can't be farmed with
 * repeat bookings between friends.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('artisan_stars', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('booking_id')->unique()->constrained()->cascadeOnDelete();
            $table->foreignUlid('customer_id')->constrained('users')->cascadeOnDelete();
            $table->string('trade', 40);
            $table->char('month', 7);                 // 2026-11, Lagos time
            $table->unsignedSmallInteger('year');     // 2026
            $table->timestamp('created_at')->useCurrent();

            $table->index(['trade', 'month']);
            $table->index(['trade', 'year']);
            $table->index(['shop_id', 'customer_id', 'month']);
        });

        Schema::table('shops', function (Blueprint $table) {
            $table->unsignedInteger('stars_count')->default(0)->after('services_status');
        });
    }

    public function down(): void
    {
        Schema::table('shops', fn (Blueprint $table) => $table->dropColumn('stars_count'));
        Schema::dropIfExists('artisan_stars');
    }
};
