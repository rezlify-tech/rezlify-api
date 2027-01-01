<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** What a person chose when they first came to Rezlify AI. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('rezai_profiles', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('user_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('theme', 5)->default('light');
            $table->boolean('news')->default(true);
            $table->string('role', 20)->nullable();
            $table->string('team', 10)->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('rezai_profiles');
    }
};
