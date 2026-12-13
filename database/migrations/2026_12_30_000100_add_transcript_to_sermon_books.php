<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** A book started from a recording remembers how far the turning-into-text has got. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sermon_books', function (Blueprint $table) {
            $table->string('transcript_status', 12)->nullable();
            $table->unsignedTinyInteger('transcript_progress')->default(0);
            $table->string('transcript_error', 200)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('sermon_books', function (Blueprint $table) {
            $table->dropColumn(['transcript_status', 'transcript_progress', 'transcript_error']);
        });
    }
};
