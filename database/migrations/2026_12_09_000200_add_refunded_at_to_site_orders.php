<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** payment_status gains "refunded": the customer's money has been sent back through Paystack. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('site_orders', function (Blueprint $table) {
            $table->timestamp('refunded_at')->nullable()->after('release_at');
        });
    }

    public function down(): void
    {
        Schema::table('site_orders', function (Blueprint $table) {
            $table->dropColumn('refunded_at');
        });
    }
};
