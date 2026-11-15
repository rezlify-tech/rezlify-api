<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        /*
         * pending_payment -> paid -> handed_over -> confirmed -> released
         * pending_payment -> cancelled | paid -> refunded | handed_over -> disputed
         */
        Schema::create('orders', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->string('reference', 20)->unique();              // e.g. RZ-7KQ2M9
            $table->foreignUlid('listing_id')->constrained()->restrictOnDelete();
            $table->foreignUlid('buyer_id')->constrained('users')->restrictOnDelete();
            $table->foreignUlid('seller_id')->constrained('users')->restrictOnDelete();
            $table->unsignedInteger('quantity')->default(1);
            $table->unsignedBigInteger('item_amount');              // kobo, what the buyer pays
            $table->unsignedBigInteger('fee_amount');               // kobo, platform fee (seller pays)
            $table->unsignedBigInteger('seller_amount');            // kobo, what the seller receives
            $table->string('status', 30)->default('pending_payment');
            $table->string('delivery_method', 20)->default('meetup'); // meetup, seller_delivery
            $table->text('delivery_note')->nullable();
            $table->timestamp('paid_at')->nullable();
            $table->timestamp('handed_over_at')->nullable();
            $table->timestamp('auto_release_at')->nullable()->index();
            $table->timestamp('confirmed_at')->nullable();
            $table->timestamp('released_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamp('refunded_at')->nullable();
            $table->timestamps();

            $table->index(['buyer_id', 'status']);
            $table->index(['seller_id', 'status']);
            $table->index('status');
        });

        // Money coming in from the buyer.
        Schema::create('payments', function (Blueprint $table) {
            $table->id();
            $table->foreignUlid('order_id')->constrained()->restrictOnDelete();
            $table->string('provider', 20);                        // vfd
            $table->string('provider_reference')->nullable()->unique();
            $table->string('virtual_account_number', 20)->nullable();
            $table->string('virtual_account_bank')->nullable();
            $table->unsignedBigInteger('amount');                  // kobo
            $table->string('status', 20)->default('pending');      // pending, successful, failed, expired
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('paid_at')->nullable();
            $table->jsonb('payload')->nullable();
            $table->timestamps();

            $table->index(['order_id', 'status']);
        });

        // Money going out to the seller.
        Schema::create('payouts', function (Blueprint $table) {
            $table->id();
            $table->foreignUlid('order_id')->constrained()->restrictOnDelete();
            $table->foreignUlid('user_id')->constrained()->restrictOnDelete();
            $table->foreignId('payout_account_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('amount');                  // kobo
            $table->string('provider_reference')->nullable()->unique();
            $table->string('status', 20)->default('pending');      // pending, processing, successful, failed
            $table->text('failure_reason')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamps();

            $table->index('status');
        });

        // Where every naira is at any moment.
        Schema::create('ledger_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignUlid('order_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('account', 30);                         // escrow, platform_fees, seller_payable, refunds
            $table->string('direction', 6);                        // debit, credit
            $table->unsignedBigInteger('amount');                  // kobo
            $table->string('description')->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index('account');
            $table->index('order_id');
        });

        // Full history of every order.
        Schema::create('order_events', function (Blueprint $table) {
            $table->id();
            $table->foreignUlid('order_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('actor_id')->nullable()->constrained('users')->nullOnDelete(); // null = system
            $table->string('from_status', 30)->nullable();
            $table->string('to_status', 30);
            $table->text('note')->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index('order_id');
        });

        Schema::create('disputes', function (Blueprint $table) {
            $table->id();
            $table->foreignUlid('order_id')->unique()->constrained()->restrictOnDelete();
            $table->foreignUlid('opened_by')->constrained('users')->restrictOnDelete();
            $table->string('reason', 30);                          // not_received, not_as_described, damaged, fake, other
            $table->text('description');
            $table->string('status', 20)->default('open');         // open, under_review, resolved_buyer, resolved_seller, resolved_split
            $table->text('resolution_note')->nullable();
            $table->foreignUlid('resolved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('resolved_at')->nullable();
            $table->timestamps();

            $table->index('status');
        });

        Schema::create('dispute_evidence', function (Blueprint $table) {
            $table->id();
            $table->foreignId('dispute_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('user_id')->constrained()->cascadeOnDelete();
            $table->string('path');
            $table->text('note')->nullable();
            $table->timestamp('created_at')->useCurrent();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('dispute_evidence');
        Schema::dropIfExists('disputes');
        Schema::dropIfExists('order_events');
        Schema::dropIfExists('ledger_entries');
        Schema::dropIfExists('payouts');
        Schema::dropIfExists('payments');
        Schema::dropIfExists('orders');
    }
};