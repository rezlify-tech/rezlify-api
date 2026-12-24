<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Visitors can report an event or form without an account. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('reports', function (Blueprint $table) {
            $table->ulid('reporter_id')->nullable()->change();
            $table->string('reporter_key', 64)->nullable();
            $table->string('reporter_email', 160)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('reports', function (Blueprint $table) {
            $table->dropColumn(['reporter_key', 'reporter_email']);
        });
    }
};
