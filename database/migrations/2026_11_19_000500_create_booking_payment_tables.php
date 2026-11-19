<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Booking an artisan, step two: the invoice, payment held by Rezlify, "job done", payout, and
 * disputes. All amounts are in kobo.
 *
 *   accepted → quoted (invoice sent) → paid (money held) → [artisan: job done] → completed (artisan paid)
 *                                          └→ disputed → completed | refunded (staff decide)
 *                                          └→ refunded (artisan can't do it)
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('bookings', function (Blueprint $table) {
            $table->json('invoice_items')->nullable();                 // [{label, amount}] amounts in kobo
            $table->text('invoice_note')->nullable();
            $table->unsignedBigInteger('invoice_total')->nullable();   // the artisan's price
            $table->unsignedBigInteger('fee_amount')->nullable();      // Rezlify's fee, from the artisan's side
            $table->unsignedBigInteger('charge_amount')->nullable();   // payment charge the customer pays on top
            $table->unsignedBigInteger('artisan_amount')->nullable();  // what the artisan receives
            $table->timestamp('invoiced_at')->nullable();
            $table->timestamp('paid_at')->nullable();
            $table->timestamp('done_at')->nullable();                  // artisan: "job done"
            $table->timestamp('release_at')->nullable()->index();      // paid out automatically after this
            $table->timestamp('completed_at')->nullable()->index();    // artisan paid: counts for rankings
            $table->timestamp('refunded_at')->nullable();
            $table->unsignedBigInteger('refunded_amount')->nullable();
        });

        // Money coming in from the customer.
        Schema::create('booking_payments', function (Blueprint $table) {
            $table->id();
            $table->foreignUlid('booking_id')->constrained()->restrictOnDelete();
            $table->string('provider', 20);
            $table->string('provider_reference')->nullable()->unique();
            $table->string('account_number', 20)->nullable();
            $table->string('bank_name')->nullable();
            $table->string('account_name')->nullable();
            $table->unsignedBigInteger('amount');
            $table->string('status', 20)->default('pending');         // pending | successful | expired
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('paid_at')->nullable();
            $table->json('payload')->nullable();
            $table->string('refund_reference')->nullable();
            $table->timestamps();

            $table->index(['booking_id', 'status']);
        });

        // Money going out to the artisan.
        Schema::create('booking_payouts', function (Blueprint $table) {
            $table->id();
            $table->foreignUlid('booking_id')->unique()->constrained()->restrictOnDelete();
            $table->foreignUlid('user_id')->constrained()->restrictOnDelete();
            $table->foreignId('payout_account_id')->nullable()->constrained()->nullOnDelete();
            $table->unsignedBigInteger('amount');
            $table->string('provider_reference')->nullable()->unique();
            $table->string('status', 20)->default('pending');         // pending | processing | successful | failed
            $table->text('failure_reason')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamps();

            $table->index('status');
        });

        Schema::create('booking_disputes', function (Blueprint $table) {
            $table->id();
            $table->foreignUlid('booking_id')->unique()->constrained()->restrictOnDelete();
            $table->foreignUlid('opened_by')->constrained('users')->restrictOnDelete();
            $table->string('reason', 30);
            $table->text('description');
            $table->string('status', 20)->default('open');            // open | resolved
            $table->string('outcome', 20)->nullable();                // refund | release | split
            $table->unsignedBigInteger('refund_amount')->nullable();
            $table->text('resolution_note')->nullable();
            $table->foreignUlid('resolved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('resolved_at')->nullable();
            $table->timestamps();
        });

        // The ledger covers bookings too.
        Schema::table('ledger_entries', function (Blueprint $table) {
            $table->foreignUlid('booking_id')->nullable()->constrained()->restrictOnDelete();
            $table->index('booking_id');
        });
    }

    public function down(): void
    {
        Schema::table('ledger_entries', function (Blueprint $table) {
            $table->dropConstrainedForeignId('booking_id');
        });
        Schema::dropIfExists('booking_disputes');
        Schema::dropIfExists('booking_payouts');
        Schema::dropIfExists('booking_payments');
        Schema::table('bookings', function (Blueprint $table) {
            $table->dropIndex(['release_at']);
            $table->dropIndex(['completed_at']);
            $table->dropColumn([
                'invoice_items', 'invoice_note', 'invoice_total', 'fee_amount', 'charge_amount', 'artisan_amount',
                'invoiced_at', 'paid_at', 'done_at', 'release_at', 'completed_at', 'refunded_at', 'refunded_amount',
            ]);
        });
    }
};
