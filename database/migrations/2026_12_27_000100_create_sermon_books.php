<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Sermon books a person writes and designs. chapters is a list of {id, title, body}; cover is the cover design
 * (its pictures are kept as files, not inside this column); back holds the back cover words; settings the page look.
 * paid_at stays empty until the book is published (a later step), which is what unlocks the PDF and sharing.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sermon_books', function (Blueprint $table) {
            $table->id();
            $table->foreignUlid('user_id')->constrained()->cascadeOnDelete();
            $table->string('title', 160);
            $table->string('subtitle', 200)->nullable();
            $table->string('author', 100)->nullable();
            $table->string('design', 16)->default('classic');
            $table->json('settings')->nullable();
            $table->json('chapters')->nullable();
            $table->json('cover')->nullable();
            $table->json('back')->nullable();
            $table->unsignedBigInteger('audio_id')->nullable();
            $table->timestamp('paid_at')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'updated_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sermon_books');
    }
};
