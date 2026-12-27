<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Paystack's charge on a Buy now order, when the seller covers it (kobo).
        Schema::table('orders', function (Blueprint $table) {
            $table->unsignedBigInteger('processor_fee')->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('orders', fn (Blueprint $table) => $table->dropColumn('processor_fee'));
    }
};
