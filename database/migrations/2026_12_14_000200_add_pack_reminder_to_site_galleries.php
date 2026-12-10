<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Remembers which expiry email a project has had for its current pack, so each is sent once. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('site_galleries', function (Blueprint $table) {
            $table->string('pack_reminder', 40)->nullable()->after('limit_expires_at');
        });
    }

    public function down(): void
    {
        Schema::table('site_galleries', function (Blueprint $table) {
            $table->dropColumn('pack_reminder');
        });
    }
};
