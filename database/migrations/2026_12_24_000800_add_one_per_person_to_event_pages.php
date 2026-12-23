<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The organiser can allow each person only one response or ticket, told apart by email or phone. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('event_pages', fn (Blueprint $table) => $table->boolean('one_per_person')->default(false));
    }

    public function down(): void
    {
        Schema::table('event_pages', fn (Blueprint $table) => $table->dropColumn('one_per_person'));
    }
};
