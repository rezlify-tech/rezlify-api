<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Delivery on website orders: the owner's delivery rules (a flat fee and/or fees by area, who is paid the fee,
 * how long it takes), what each order was charged, and the "out for delivery" step with an optional rider.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sites', function (Blueprint $table) {
            // { enabled, flat_fee, areas: [{ name, fee }], fee_pay: online|rider, eta }. Null means the old behaviour: delivery on, no fee.
            $table->json('delivery')->nullable();
        });

        Schema::table('site_orders', function (Blueprint $table) {
            $table->unsignedBigInteger('delivery_fee')->default(0);
            $table->string('delivery_area', 80)->nullable();
            // true: the fee is part of what the customer pays with the order. false: they pay the rider.
            $table->boolean('delivery_fee_online')->default(false);
            $table->string('delivery_eta', 80)->nullable();
            $table->timestamp('dispatched_at')->nullable();
            $table->string('rider_name', 80)->nullable();
            $table->string('rider_phone', 20)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('site_orders', function (Blueprint $table) {
            $table->dropColumn(['delivery_fee', 'delivery_area', 'delivery_fee_online', 'delivery_eta', 'dispatched_at', 'rider_name', 'rider_phone']);
        });
        Schema::table('sites', function (Blueprint $table) {
            $table->dropColumn('delivery');
        });
    }
};
