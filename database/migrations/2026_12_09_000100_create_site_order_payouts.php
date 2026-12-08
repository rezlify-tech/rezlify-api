<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Paying businesses for website orders customers paid online. All amounts are kobo.
 * The split is fixed when the customer pays; release_at is when the business may be paid.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('site_orders', function (Blueprint $table) {
            $table->unsignedBigInteger('provider_fee')->nullable()->after('paid_at');   // Paystack's charge to us
            $table->unsignedBigInteger('rezlify_fee')->nullable()->after('provider_fee');
            $table->unsignedBigInteger('owner_amount')->nullable()->after('rezlify_fee'); // what the business receives
            $table->timestamp('release_at')->nullable()->after('owner_amount');

            $table->index(['payment_status', 'status', 'release_at']);
        });

        Schema::create('site_order_payouts', function (Blueprint $table) {
            $table->id();
            $table->foreignUlid('site_order_id')->unique()->constrained()->restrictOnDelete();
            $table->foreignUlid('user_id')->constrained()->restrictOnDelete();
            $table->foreignId('payout_account_id')->nullable()->constrained()->nullOnDelete();
            $table->unsignedBigInteger('amount');
            $table->string('provider_reference')->nullable()->unique();
            $table->string('status', 20)->default('processing');   // processing | successful | failed
            $table->text('failure_reason')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamps();

            $table->index('status');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('site_order_payouts');
        Schema::table('site_orders', function (Blueprint $table) {
            $table->dropIndex(['payment_status', 'status', 'release_at']);
            $table->dropColumn(['provider_fee', 'rezlify_fee', 'owner_amount', 'release_at']);
        });
    }
};
