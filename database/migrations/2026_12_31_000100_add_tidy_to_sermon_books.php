<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The AI tidy of a book's text: how far it has got, and the tidied version waiting for the author to accept or refuse. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sermon_books', function (Blueprint $table) {
            $table->string('ai_status', 12)->nullable();
            $table->unsignedTinyInteger('ai_progress')->default(0);
            $table->string('ai_error', 200)->nullable();
            $table->string('ai_strength', 8)->nullable();
            $table->json('ai_draft')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('sermon_books', function (Blueprint $table) {
            $table->dropColumn(['ai_status', 'ai_progress', 'ai_error', 'ai_strength', 'ai_draft']);
        });
    }
};
