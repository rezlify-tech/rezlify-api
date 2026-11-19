<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Booking an artisan, step one: the customer sends a request (what they need, photos, when,
 * how they'll meet) and the artisan accepts or declines. Quotes, payment and "job done" come next.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bookings', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->string('reference', 20)->unique();                 // RZK-4F7Q2M, for support and receipts
            $table->foreignUlid('customer_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->string('trade', 40);
            $table->string('mode', 20);                                // home | walk_in | drop_off
            $table->string('status', 20)->default('requested')->index(); // requested | accepted | declined | cancelled | expired
            $table->json('details')->nullable();                       // the trade's own answers, with their labels
            $table->text('note');
            $table->string('when_type', 10);                           // date | datetime
            $table->dateTime('wanted_at');
            $table->string('address', 200)->nullable();                // where to come, for "comes to you"
            $table->string('landmark', 120)->nullable();
            $table->foreignId('city_id')->nullable()->constrained()->nullOnDelete();
            $table->text('reply')->nullable();                         // the artisan's message when accepting or declining
            $table->timestamp('expires_at')->nullable();               // unanswered requests close after this
            $table->timestamp('responded_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamps();

            $table->index(['shop_id', 'status', 'created_at']);
            $table->index(['customer_id', 'created_at']);
        });

        Schema::create('booking_photos', function (Blueprint $table) {
            $table->id();
            $table->foreignUlid('booking_id')->constrained()->cascadeOnDelete();
            $table->string('path');
            $table->unsignedInteger('width')->nullable();
            $table->unsignedInteger('height')->nullable();
            $table->unsignedTinyInteger('sort_order')->default(0);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('booking_photos');
        Schema::dropIfExists('bookings');
    }
};
