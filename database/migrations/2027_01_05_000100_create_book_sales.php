<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Readers buying a published book from its author's website, and paying the author for it. All amounts are kobo.
 * The split is fixed when the reader pays; release_at is when the author may be paid.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('book_sales', function (Blueprint $table) {
            $table->id();
            $table->foreignId('sermon_book_id')->constrained()->restrictOnDelete();
            $table->foreignUlid('user_id')->constrained()->restrictOnDelete();   // the author, who is paid
            $table->string('buyer_name', 120)->nullable();
            $table->string('buyer_email', 190);
            $table->string('reference', 40)->unique();
            $table->unsignedBigInteger('amount');                                 // what the reader pays
            $table->string('status', 20)->default('pending');                     // pending | paid | failed
            $table->unsignedBigInteger('provider_fee')->nullable();               // Paystack's charge to us
            $table->unsignedBigInteger('rezlify_fee')->nullable();
            $table->unsignedBigInteger('author_amount')->nullable();              // what the author receives
            $table->timestamp('paid_at')->nullable();
            $table->timestamp('release_at')->nullable();
            $table->timestamp('refunded_at')->nullable();
            $table->timestamps();

            $table->index(['status', 'release_at']);
            $table->index('user_id');
        });

        Schema::create('book_sale_payouts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('book_sale_id')->unique()->constrained()->restrictOnDelete();
            $table->foreignUlid('user_id')->constrained()->restrictOnDelete();
            $table->foreignId('payout_account_id')->nullable()->constrained()->nullOnDelete();
            $table->unsignedBigInteger('amount');
            $table->string('provider_reference')->nullable()->unique();
            $table->string('status', 20)->default('processing');                 // processing | successful | failed
            $table->text('failure_reason')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamps();

            $table->index('status');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('book_sale_payouts');
        Schema::dropIfExists('book_sales');
    }
};
