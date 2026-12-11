<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** A delivery order can carry the time of day the customer chose: morning, afternoon or evening. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('site_orders', function (Blueprint $table) {
            $table->string('delivery_slot', 12)->nullable()->after('needed_on');
        });
    }

    public function down(): void
    {
        Schema::table('site_orders', function (Blueprint $table) {
            $table->dropColumn('delivery_slot');
        });
    }
};
