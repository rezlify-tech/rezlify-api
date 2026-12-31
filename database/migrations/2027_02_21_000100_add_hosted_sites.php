<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Websites people bring themselves, their versions, and what visitors report about them. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('hosted_sites', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('user_id')->constrained()->cascadeOnDelete();
            $table->string('name', 30)->unique();
            $table->unsignedInteger('live_version')->nullable();
            $table->timestamp('taken_down_at')->nullable();
            $table->timestamp('removed_at')->nullable();
            $table->string('removed_reason', 300)->nullable();
            $table->timestamps();
        });

        Schema::create('hosted_versions', function (Blueprint $table) {
            $table->id();
            $table->foreignUlid('hosted_site_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('number');
            $table->string('source', 10);
            $table->unsignedInteger('files');
            $table->unsignedBigInteger('bytes');
            $table->timestamps();
            $table->unique(['hosted_site_id', 'number']);
        });

        Schema::create('hosted_reports', function (Blueprint $table) {
            $table->id();
            $table->foreignUlid('hosted_site_id')->constrained()->cascadeOnDelete();
            $table->string('reason', 1000);
            $table->string('email', 190)->nullable();
            $table->timestamp('handled_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('hosted_reports');
        Schema::dropIfExists('hosted_versions');
        Schema::dropIfExists('hosted_sites');
    }
};
