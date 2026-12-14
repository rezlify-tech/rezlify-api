<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** The text of each finished piece of a long recording, so a transcription that stops can carry on instead of starting again. */
    public function up(): void
    {
        Schema::table('sermon_books', function (Blueprint $table) {
            $table->longText('transcript_parts')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('sermon_books', function (Blueprint $table) {
            $table->dropColumn('transcript_parts');
        });
    }
};
