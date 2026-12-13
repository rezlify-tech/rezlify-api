<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Publishing a sermon book is paid for once, on Paystack. This keeps each payment as the record of what was paid. amount and fees are in kobo. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sermon_book_purchases', function (Blueprint $table) {
            $table->id();
            $table->foreignUlid('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('sermon_book_id')->nullable()->constrained('sermon_books')->nullOnDelete();
            $table->unsignedBigInteger('amount');
            $table->unsignedBigInteger('fees')->default(0);
            $table->string('reference', 40)->unique();
            $table->string('status', 12)->default('pending');
            $table->timestamp('paid_at')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'created_at']);
            $table->index('sermon_book_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sermon_book_purchases');
    }
};
