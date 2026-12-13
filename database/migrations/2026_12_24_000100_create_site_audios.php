<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The audio library: recordings a person uploads (sermons, teachings, voice notes) to play on their website, download,
 * or later turn into a book. play_path is the file that plays on every phone (an MP3, or the upload itself when it already
 * is one); original_path is exactly what was uploaded. status: processing | ready | failed.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('site_audios', function (Blueprint $table) {
            $table->id();
            $table->foreignUlid('user_id')->constrained()->cascadeOnDelete();
            $table->string('title', 160);
            $table->string('original_name', 200)->nullable();
            $table->string('original_path')->nullable();
            $table->string('play_path')->nullable();
            $table->unsignedBigInteger('original_bytes')->default(0);
            $table->unsignedBigInteger('play_bytes')->default(0);
            $table->unsignedInteger('seconds')->nullable();
            $table->string('status', 12)->default('processing');
            $table->string('error', 200)->nullable();
            $table->timestamps();

            $table->index(['user_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('site_audios');
    }
};
