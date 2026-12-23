<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // What someone sees, and where they go next, after filling a form or registering.
        Schema::table('event_pages', function (Blueprint $table) {
            $table->string('thanks_message', 500)->nullable();
            $table->string('redirect_url', 500)->nullable();
            $table->string('redirect_label', 40)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('event_pages', function (Blueprint $table) {
            $table->dropColumn(['thanks_message', 'redirect_url', 'redirect_label']);
        });
    }
};
