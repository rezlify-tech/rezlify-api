<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('payout_accounts', 'paystack_recipient')) {
            Schema::table('payout_accounts', function (Blueprint $table) {
                // Paystack's code for this bank account, made the first time we pay it.
                $table->string('paystack_recipient', 40)->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('payout_accounts', 'paystack_recipient')) {
            Schema::table('payout_accounts', fn (Blueprint $table) => $table->dropColumn('paystack_recipient'));
        }
    }
};
