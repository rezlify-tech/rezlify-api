<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('event_pages', function (Blueprint $table) {
            // How many tickets one person can book at once, themselves included.
            $table->unsignedTinyInteger('max_per_booking')->default(5);
        });
    }

    public function down(): void
    {
        Schema::table('event_pages', function (Blueprint $table) {
            $table->dropColumn('max_per_booking');
        });
    }
};
