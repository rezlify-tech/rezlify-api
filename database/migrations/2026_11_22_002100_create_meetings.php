<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Video meetings: up to 4 people, up to 35 minutes, browser to browser (WebRTC) with our own
 * TURN server. Each account can start one a day; a start counts once someone else joins.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('meetings', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->string('code', 12)->unique();
            $table->foreignUlid('host_id')->constrained('users')->cascadeOnDelete();
            $table->foreignUlid('booking_id')->nullable()->constrained()->nullOnDelete();
            $table->string('title', 80)->nullable();
            $table->unsignedTinyInteger('max_people');
            $table->unsignedSmallInteger('minutes');
            $table->string('status', 10)->default('open')->index();
            // When the second person joined: the start counts and the clock starts.
            $table->timestamp('counted_at')->nullable()->index();
            $table->timestamp('ends_at')->nullable();
            $table->timestamp('ended_at')->nullable();
            $table->string('end_reason', 20)->nullable();
            $table->timestamps();
            $table->index(['host_id', 'counted_at']);
        });

        Schema::create('meeting_participants', function (Blueprint $table) {
            $table->id();
            $table->foreignUlid('meeting_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('user_id')->constrained()->cascadeOnDelete();
            $table->timestamp('joined_at');
            $table->timestamp('left_at')->nullable();
            $table->unique(['meeting_id', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('meeting_participants');
        Schema::dropIfExists('meetings');
    }
};
