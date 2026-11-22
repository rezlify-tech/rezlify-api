<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Meetings made ahead: "for later" (a link to use any time in the next 30 days) and "scheduled"
 * (a date and time, shown on the day). Instant meetings are as before.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('meetings', function (Blueprint $table) {
            $table->string('kind', 10)->default('instant')->after('title');
            $table->timestamp('scheduled_for')->nullable()->after('kind')->index();
        });
    }

    public function down(): void
    {
        Schema::table('meetings', function (Blueprint $table) {
            $table->dropColumn(['kind', 'scheduled_for']);
        });
    }
};
