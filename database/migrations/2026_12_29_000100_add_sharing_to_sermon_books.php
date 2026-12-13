<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** A published sermon book can be read through a share link, optionally behind a PIN. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sermon_books', function (Blueprint $table) {
            $table->string('share_token', 16)->nullable()->unique();
            $table->boolean('share_on')->default(false);
            $table->string('share_pin', 100)->nullable();
            $table->boolean('share_pdf')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('sermon_books', function (Blueprint $table) {
            $table->dropUnique(['share_token']);
            $table->dropColumn(['share_token', 'share_on', 'share_pin', 'share_pdf']);
        });
    }
};
