<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('event_pages', function (Blueprint $table) {
            // What is asked about each extra person in a booking.
            $table->json('group_fields')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('event_pages', function (Blueprint $table) {
            $table->dropColumn('group_fields');
        });
    }
};
