<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Staff open the version waiting for review with their own short-lived link (separate from the owner's preview link). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sites', function (Blueprint $table) {
            $table->string('review_token', 64)->nullable();
            $table->timestamp('review_token_expires_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('sites', function (Blueprint $table) {
            $table->dropColumn(['review_token', 'review_token_expires_at']);
        });
    }
};
