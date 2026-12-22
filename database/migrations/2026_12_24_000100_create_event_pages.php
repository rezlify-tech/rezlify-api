<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Free forms and event pages made in Studio. Anyone with the link can register; no account needed.
        Schema::create('event_pages', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('user_id')->constrained()->cascadeOnDelete();
            $table->string('slug', 90)->unique();
            $table->string('kind', 10)->default('event');
            $table->string('title', 120);
            $table->text('description')->nullable();
            $table->string('venue', 160)->nullable();
            $table->string('city', 80)->nullable();
            $table->timestamp('starts_at')->nullable();
            $table->timestamp('ends_at')->nullable();
            $table->timestamp('closes_at')->nullable();
            $table->unsignedInteger('capacity')->nullable();
            $table->string('design', 20)->default('poster');
            $table->json('theme')->nullable();
            $table->string('banner_path')->nullable();
            $table->string('logo_path')->nullable();
            $table->json('questions')->nullable();
            $table->string('status', 10)->default('draft');
            $table->unsignedInteger('registrations_count')->default(0);
            $table->timestamp('suspended_at')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'created_at']);
        });

        Schema::create('event_ticket_types', function (Blueprint $table) {
            $table->id();
            $table->foreignUlid('event_page_id')->constrained()->cascadeOnDelete();
            $table->string('name', 60);
            $table->unsignedInteger('price_naira')->default(0);
            $table->unsignedInteger('capacity')->nullable();
            $table->unsignedInteger('registrations_count')->default(0);
            $table->unsignedSmallInteger('position')->default(0);
            $table->timestamps();
        });

        Schema::create('event_registrations', function (Blueprint $table) {
            $table->id();
            $table->foreignUlid('event_page_id')->constrained()->cascadeOnDelete();
            $table->foreignId('event_ticket_type_id')->nullable()->constrained()->nullOnDelete();
            $table->string('name', 80)->nullable();
            $table->string('email', 160)->nullable();
            $table->string('phone', 20)->nullable();
            $table->json('answers')->nullable();
            $table->string('code', 10)->unique();
            $table->boolean('wants_updates')->default(false);
            $table->timestamp('checked_in_at')->nullable();
            $table->timestamps();

            $table->index(['event_page_id', 'email']);
            $table->index(['event_page_id', 'phone']);
            $table->index(['event_page_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('event_registrations');
        Schema::dropIfExists('event_ticket_types');
        Schema::dropIfExists('event_pages');
    }
};
