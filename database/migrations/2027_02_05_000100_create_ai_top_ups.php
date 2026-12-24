<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Extra AI tries a person paid for. Each row is one payment: how many tries it gave, how many are used, and until when. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ai_top_ups', function (Blueprint $table) {
            $table->id();
            $table->foreignUlid('user_id')->constrained()->cascadeOnDelete();
            $table->string('feature', 30);
            $table->unsignedSmallInteger('uses');
            $table->unsignedSmallInteger('used')->default(0);
            $table->unsignedBigInteger('amount');
            $table->unsignedBigInteger('fees')->default(0);
            $table->string('reference', 40)->unique();
            $table->string('status', 12)->default('pending');
            $table->timestamp('paid_at')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'feature', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_top_ups');
    }
};
