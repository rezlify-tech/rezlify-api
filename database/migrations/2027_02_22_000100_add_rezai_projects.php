<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Websites being made with Rezlify AI, before and after they are published. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('rezai_projects', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('user_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('hosted_site_id')->nullable()->constrained()->nullOnDelete();
            $table->string('title', 80);
            $table->string('status', 10);
            $table->string('step', 10)->nullable();
            $table->json('pages')->nullable();
            $table->json('messages');
            $table->string('error', 300)->nullable();
            $table->unsignedInteger('version')->default(0);
            $table->unsignedInteger('published_version')->nullable();
            $table->string('preview_token', 40)->unique();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('rezai_projects');
    }
};
