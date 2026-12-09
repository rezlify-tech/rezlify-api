<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Client galleries: an optional PIN (kept encrypted, so the photographer can read it back and tell the client)
 * and an optional day after which the link stops working.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('site_galleries', function (Blueprint $table) {
            $table->text('pin')->nullable()->after('is_active');
            $table->timestamp('expires_at')->nullable()->after('pin');
        });
    }

    public function down(): void
    {
        Schema::table('site_galleries', function (Blueprint $table) {
            $table->dropColumn(['pin', 'expires_at']);
        });
    }
};
