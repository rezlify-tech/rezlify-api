<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** What readers say about a shared book: one review from each reader, which the author may hide. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sermon_book_reviews', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('sermon_book_id')->index();
            $table->string('visitor', 40);
            $table->string('name', 60);
            $table->unsignedTinyInteger('rating');
            $table->text('comment')->nullable();
            $table->boolean('hidden')->default(false);
            $table->timestamps();
            $table->unique(['sermon_book_id', 'visitor']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sermon_book_reviews');
    }
};
