<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** How many different people have opened a shared book: one row for each reader, and a running total on the book. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sermon_book_reads', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('sermon_book_id');
            $table->string('visitor', 40);
            $table->timestamp('created_at')->nullable();
            $table->unique(['sermon_book_id', 'visitor']);
        });

        Schema::table('sermon_books', function (Blueprint $table) {
            $table->unsignedInteger('read_count')->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('sermon_books', function (Blueprint $table) {
            $table->dropColumn('read_count');
        });
        Schema::dropIfExists('sermon_book_reads');
    }
};
