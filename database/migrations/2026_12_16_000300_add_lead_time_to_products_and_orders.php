<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('site_products', function (Blueprint $table) {
            $table->unsignedTinyInteger('lead_days')->default(0);
            $table->string('note_label', 40)->nullable();
        });

        Schema::table('site_orders', function (Blueprint $table) {
            $table->date('needed_on')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('site_products', function (Blueprint $table) {
            $table->dropColumn(['lead_days', 'note_label']);
        });

        Schema::table('site_orders', function (Blueprint $table) {
            $table->dropColumn('needed_on');
        });
    }
};
