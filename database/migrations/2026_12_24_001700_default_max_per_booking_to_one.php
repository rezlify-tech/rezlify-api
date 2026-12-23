<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // New events start at one ticket per person. Events that already exist keep their number.
        Schema::table('event_pages', function (Blueprint $table) {
            $table->unsignedTinyInteger('max_per_booking')->default(1)->change();
        });
    }

    public function down(): void
    {
        Schema::table('event_pages', function (Blueprint $table) {
            $table->unsignedTinyInteger('max_per_booking')->default(5)->change();
        });
    }
};
