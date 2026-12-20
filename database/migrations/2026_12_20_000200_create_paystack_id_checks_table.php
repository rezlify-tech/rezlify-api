<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A BVN + bank account check Paystack is still working on. It becomes a normal identity check
        // (waiting for our team to look at the selfie) and a verified payout account once Paystack says it passed.
        Schema::create('paystack_id_checks', function (Blueprint $table) {
            $table->id();
            $table->foreignUlid('user_id')->constrained()->cascadeOnDelete();
            $table->string('customer_code')->index();
            $table->string('id_last4', 4);
            $table->string('id_hash');
            $table->string('first_name');
            $table->string('last_name');
            $table->string('bank_code', 10);
            $table->string('bank_name');
            $table->text('account_number');                   // encrypted with Laravel's encrypted cast
            $table->string('account_name');
            $table->string('selfie_path')->nullable();
            $table->string('state', 20)->default('checking'); // checking, passed, failed
            $table->text('failure_reason')->nullable();
            $table->timestamp('settled_at')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'state']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('paystack_id_checks');
    }
};
