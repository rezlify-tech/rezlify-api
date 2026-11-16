<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // In-app voice calls between a buyer and a seller. The voice itself goes browser to browser;
        // this keeps the record (who, when, how long) and drives ringing.
        Schema::create('calls', function (Blueprint $table) {
            $table->id();
            $table->foreignId('conversation_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('caller_id')->constrained('users')->cascadeOnDelete();
            $table->foreignUlid('callee_id')->constrained('users')->cascadeOnDelete();
            $table->string('status', 20)->default('ringing'); // ringing, active, ended, missed, declined, cancelled, failed
            $table->timestamp('answered_at')->nullable();
            $table->timestamp('ended_at')->nullable();
            $table->unsignedInteger('duration_seconds')->default(0);
            $table->string('end_reason', 30)->nullable();      // hung_up, no_answer, declined, cancelled, connection_failed
            $table->timestamps();

            $table->index(['caller_id', 'status']);
            $table->index(['callee_id', 'status']);
            $table->index(['conversation_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('calls');
    }
};
