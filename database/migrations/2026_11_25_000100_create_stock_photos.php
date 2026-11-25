<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Stock photos staff curate for each trade (or a whole group, or any business), so a new
 * website looks finished before the owner adds photos of their own.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('stock_photos', function (Blueprint $table) {
            $table->id();
            $table->string('path');
            $table->unsignedInteger('width')->nullable();
            $table->unsignedInteger('height')->nullable();
            // A trade slug (App\Support\Trades), else a whole group, else (both empty) any business.
            $table->string('trade', 60)->nullable()->index();
            $table->string('group', 60)->nullable()->index();
            $table->string('alt', 160)->nullable();
            // Who took it, where required (e.g. "Photo: Ada O. / Unsplash").
            $table->string('credit', 160)->nullable();
            $table->unsignedSmallInteger('sort')->default(0);
            $table->boolean('active')->default(true);
            $table->foreignUlid('added_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_photos');
    }
};
