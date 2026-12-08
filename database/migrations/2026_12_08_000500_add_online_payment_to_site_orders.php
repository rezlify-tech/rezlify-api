<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Customers pay website orders online (Paystack), into Rezlify's account; Rezlify pays the business out later.
 *
 * payment_status: unpaid (settled directly with the business) | pending (waiting for the customer to pay)
 *                 | paid | expired (never paid, order cancelled) | refund_due (paid after the order had expired)
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('site_orders', function (Blueprint $table) {
            // Ours, sent to Paystack; the same reference comes back in notifications.
            $table->string('payment_reference', 40)->nullable()->unique()->after('payment_status');
            $table->unsignedBigInteger('amount_paid')->nullable()->after('payment_reference');
            $table->timestamp('payment_expires_at')->nullable()->after('amount_paid');
            $table->timestamp('paid_at')->nullable()->after('payment_expires_at');

            $table->index(['payment_status', 'payment_expires_at']);
        });
    }

    public function down(): void
    {
        Schema::table('site_orders', function (Blueprint $table) {
            $table->dropIndex(['payment_status', 'payment_expires_at']);
            $table->dropUnique(['payment_reference']);
            $table->dropColumn(['payment_reference', 'amount_paid', 'payment_expires_at', 'paid_at']);
        });
    }
};
