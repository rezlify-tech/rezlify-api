<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** A link for door staff, and which phone let each person in. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('event_pages', function (Blueprint $table) {
            $table->string('door_token', 48)->nullable()->unique();
        });
        Schema::table('event_registrations', function (Blueprint $table) {
            $table->string('checked_in_gate', 60)->nullable();
            // The scan that let them in, so a phone that sends it twice isn't told it was used.
            $table->string('checked_in_ref', 40)->nullable();
            $table->index(['event_page_id', 'updated_at']);
        });
    }

    public function down(): void
    {
        Schema::table('event_pages', function (Blueprint $table) {
            $table->dropUnique(['door_token']);
            $table->dropColumn('door_token');
        });
        Schema::table('event_registrations', function (Blueprint $table) {
            $table->dropIndex(['event_page_id', 'updated_at']);
            $table->dropColumn(['checked_in_gate', 'checked_in_ref']);
        });
    }
};
