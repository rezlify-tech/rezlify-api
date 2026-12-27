<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Paystack's charge on a booking, when the artisan covers it (kobo).
        Schema::table('bookings', function (Blueprint $table) {
            $table->unsignedBigInteger('processor_fee')->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('bookings', fn (Blueprint $table) => $table->dropColumn('processor_fee'));
    }
};
