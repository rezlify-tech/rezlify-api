<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('event_pages', fn (Blueprint $table) => $table->string('flyer_when', 8)->default('after'));
    }

    public function down(): void
    {
        Schema::table('event_pages', fn (Blueprint $table) => $table->dropColumn('flyer_when'));
    }
};
