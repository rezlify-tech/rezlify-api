<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Client galleries: a photographer makes a project (a birthday party), uploads the pictures and shares one private link.
 * download: off | web (the 1600px picture) | original. photo_limit is per project; the free limit can be raised once paid.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('site_galleries', function (Blueprint $table) {
            $table->id();
            $table->foreignUlid('site_id')->constrained()->cascadeOnDelete();
            $table->string('title', 120);
            $table->string('token', 32)->unique();
            $table->string('download', 10)->default('web');
            $table->unsignedInteger('photo_limit')->default(20);
            $table->date('event_date')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->index(['site_id', 'created_at']);
        });

        Schema::create('site_gallery_photos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('site_gallery_id')->constrained('site_galleries')->cascadeOnDelete();
            $table->string('path');
            $table->string('original_path')->nullable();
            $table->string('original_name', 160)->nullable();
            $table->unsignedSmallInteger('width')->nullable();
            $table->unsignedSmallInteger('height')->nullable();
            $table->unsignedInteger('position')->default(0);
            $table->timestamps();

            $table->index(['site_gallery_id', 'position']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('site_gallery_photos');
        Schema::dropIfExists('site_galleries');
    }
};
