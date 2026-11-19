<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The feed. Anyone can post: a business or artisan showing work or new stock (shop_id set),
 * or a person asking for help ("looking for a team of electricians"). Every post has a town,
 * so the feed can show what's near you, and can be tagged with a trade.
 * hidden_at is set when our team takes a post down.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('posts', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('shop_id')->nullable()->constrained()->cascadeOnDelete();
            $table->text('body')->nullable();
            $table->string('trade', 60)->nullable();
            $table->foreignId('state_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('city_id')->nullable()->constrained()->nullOnDelete();
            $table->unsignedTinyInteger('photos_count')->default(0);
            $table->timestamp('hidden_at')->nullable();
            $table->string('hidden_reason')->nullable();
            $table->timestamps();

            $table->index(['hidden_at', 'created_at']);
            $table->index(['shop_id', 'created_at']);
            $table->index(['user_id', 'created_at']);
            $table->index(['city_id', 'created_at']);
            $table->index(['trade', 'created_at']);
        });

        Schema::create('post_photos', function (Blueprint $table) {
            $table->id();
            $table->foreignUlid('post_id')->constrained()->cascadeOnDelete();
            $table->string('path');
            $table->unsignedSmallInteger('width')->nullable();
            $table->unsignedSmallInteger('height')->nullable();
            $table->unsignedTinyInteger('sort_order')->default(0);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('post_photos');
        Schema::dropIfExists('posts');
    }
};
