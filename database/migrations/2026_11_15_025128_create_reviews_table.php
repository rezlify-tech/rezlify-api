<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Only after a completed order, one review per order.
        Schema::create('reviews', function (Blueprint $table) {
            $table->id();
            $table->foreignUlid('order_id')->unique()->constrained()->restrictOnDelete();
            $table->foreignUlid('reviewer_id')->constrained('users')->cascadeOnDelete();
            $table->foreignUlid('reviewee_id')->constrained('users')->cascadeOnDelete();
            $table->unsignedTinyInteger('rating');   // 1 - 5
            $table->text('comment')->nullable();
            $table->text('seller_reply')->nullable();
            $table->timestamp('replied_at')->nullable();
            $table->timestamps();

            $table->index(['reviewee_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('reviews');
    }
};