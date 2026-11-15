<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('listings', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('shop_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('category_id')->constrained()->restrictOnDelete();
            $table->string('title', 120);
            $table->string('slug', 140);
            $table->text('description');
            $table->unsignedBigInteger('price');                     // kobo
            $table->boolean('is_negotiable')->default(false);
            $table->string('condition', 20);                        // brand_new, foreign_used, nigerian_used, refurbished, faulty
            $table->unsignedInteger('quantity')->default(1);
            $table->jsonb('attributes')->nullable();                // category fields, e.g. {"storage":"128GB"}
            $table->foreignId('state_id')->constrained()->restrictOnDelete();
            $table->foreignId('city_id')->constrained()->restrictOnDelete();
            $table->string('status', 20)->default('draft');         // draft, pending_review, active, sold, paused, rejected, removed
            $table->text('rejection_reason')->nullable();
            $table->unsignedInteger('views_count')->default(0);
            $table->unsignedInteger('favorites_count')->default(0);
            $table->timestamp('boosted_until')->nullable()->index(); // sponsored ads later
            $table->timestamp('published_at')->nullable();
            $table->timestamp('sold_at')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['status', 'category_id', 'city_id', 'published_at']);
            $table->index(['status', 'published_at']);
            $table->index(['user_id', 'status']);
            $table->index('price');
        });

        // Full-text search + fast attribute filters (PostgreSQL only; skipped in SQLite tests).
        if (DB::getDriverName() === 'pgsql') {
            DB::statement(<<<'SQL'
                ALTER TABLE listings ADD COLUMN search_vector tsvector
                GENERATED ALWAYS AS (
                    setweight(to_tsvector('english', coalesce(title, '')), 'A') ||
                    setweight(to_tsvector('english', coalesce(description, '')), 'B')
                ) STORED
            SQL);
            DB::statement('CREATE INDEX listings_search_vector_index ON listings USING GIN (search_vector)');
            DB::statement('CREATE INDEX listings_attributes_index ON listings USING GIN (attributes jsonb_path_ops)');
        }

        Schema::create('listing_photos', function (Blueprint $table) {
            $table->id();
            $table->foreignUlid('listing_id')->constrained()->cascadeOnDelete();
            $table->string('path');
            $table->unsignedSmallInteger('width')->nullable();
            $table->unsignedSmallInteger('height')->nullable();
            $table->string('blurhash', 100)->nullable();
            $table->unsignedTinyInteger('sort_order')->default(0);
            $table->timestamps();

            $table->index(['listing_id', 'sort_order']);
        });

        Schema::create('favorites', function (Blueprint $table) {
            $table->foreignUlid('user_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('listing_id')->constrained()->cascadeOnDelete();
            $table->timestamp('created_at')->useCurrent();

            $table->primary(['user_id', 'listing_id']);
            $table->index('listing_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('favorites');
        Schema::dropIfExists('listing_photos');
        Schema::dropIfExists('listings');
    }
};