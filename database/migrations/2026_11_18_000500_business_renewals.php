<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Business renewals. Until online payments are live, a business pays by bank transfer,
 * taps "I've paid", and an admin confirms it with Renew. Each renewal is kept as history.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('shop_renewals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->string('status', 12)->default('requested');         // requested, confirmed, declined
            $table->unsignedInteger('amount_naira')->default(0);
            $table->unsignedTinyInteger('months')->default(0);
            $table->string('payer_name', 120)->nullable();               // the name on the transfer, to find it
            $table->string('note', 300)->nullable();                     // from the business, or the admin's reason
            $table->timestamp('period_ends_at')->nullable();             // the new end date, once confirmed
            $table->foreignUlid('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->timestamps();

            $table->index(['shop_id', 'status']);
            $table->index('status');
        });

        Schema::table('shops', function (Blueprint $table) {
            // Which reminder we last emailed, e.g. "3@2027-05-18", so each is sent once.
            $table->string('subscription_reminder', 40)->nullable()->after('subscription_ends_at');
        });
    }

    public function down(): void
    {
        Schema::table('shops', function (Blueprint $table) {
            $table->dropColumn('subscription_reminder');
        });
        Schema::dropIfExists('shop_renewals');
    }
};
