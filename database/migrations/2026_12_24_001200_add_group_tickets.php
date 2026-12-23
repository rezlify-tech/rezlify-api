<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** One person registering or paying for several. Each still gets their own registration and code. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('event_orders', function (Blueprint $table) {
            $table->unsignedSmallInteger('quantity')->default(1);
            $table->json('people')->nullable();
        });
        Schema::table('event_registrations', function (Blueprint $table) {
            // The registration of the person who booked this one.
            $table->unsignedBigInteger('booked_with')->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::table('event_orders', function (Blueprint $table) {
            $table->dropColumn(['quantity', 'people']);
        });
        Schema::table('event_registrations', function (Blueprint $table) {
            $table->dropIndex(['booked_with']);
            $table->dropColumn('booked_with');
        });
    }
};
