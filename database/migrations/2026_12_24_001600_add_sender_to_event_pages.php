<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('event_pages', function (Blueprint $table) {
            // Who ticket emails say they are from, and where a reply goes.
            $table->string('sender_name', 60)->nullable();
            $table->string('reply_to', 160)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('event_pages', function (Blueprint $table) {
            $table->dropColumn(['sender_name', 'reply_to']);
        });
    }
};
