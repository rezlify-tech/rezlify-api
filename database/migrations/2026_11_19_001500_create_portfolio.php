<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Portfolio: a business's best work (up to 10 projects), shown on its page and in search.
 * Each project has a title, a short story, up to 8 photos and an optional link
 * (YouTube, Behance, GitHub, a live website). booking_id marks work done through Rezlify.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('portfolio_projects', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->string('title', 80);
            $table->text('description')->nullable();
            $table->string('trade', 60)->nullable();
            $table->string('link', 300)->nullable();
            $table->date('completed_on')->nullable();
            $table->foreignUlid('booking_id')->nullable()->constrained()->nullOnDelete();
            $table->unsignedTinyInteger('sort_order')->default(0);
            $table->timestamps();

            $table->index(['shop_id', 'sort_order']);
        });

        Schema::create('portfolio_photos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('portfolio_project_id')->constrained()->cascadeOnDelete();
            $table->string('path');
            $table->unsignedSmallInteger('width')->nullable();
            $table->unsignedSmallInteger('height')->nullable();
            $table->unsignedTinyInteger('sort_order')->default(0);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('portfolio_photos');
        Schema::dropIfExists('portfolio_projects');
    }
};
