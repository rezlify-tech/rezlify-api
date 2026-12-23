<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Online events: the join link is private to people holding a ticket.
        Schema::table('event_pages', function (Blueprint $table) {
            $table->boolean('is_online')->default(false);
            $table->string('join_url', 500)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('event_pages', function (Blueprint $table) {
            $table->dropColumn(['is_online', 'join_url']);
        });
    }
};
