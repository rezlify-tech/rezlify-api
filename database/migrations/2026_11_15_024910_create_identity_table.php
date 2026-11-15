<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // We never store the raw NIN/BVN. Only the provider reference and last 4 digits.
        Schema::create('identity_verifications', function (Blueprint $table) {
            $table->id();
            $table->foreignUlid('user_id')->constrained()->cascadeOnDelete();
            $table->string('type', 10);                       // nin, bvn
            $table->string('provider', 30);                   // dojah, prembly, youverify
            $table->string('provider_reference')->nullable()->index();
            $table->string('id_last4', 4)->nullable();
            $table->string('name_on_record')->nullable();
            $table->string('status', 20)->default('pending'); // pending, approved, rejected
            $table->text('rejection_reason')->nullable();
            $table->timestamp('verified_at')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'status']);
        });

        Schema::create('payout_accounts', function (Blueprint $table) {
            $table->id();
            $table->foreignUlid('user_id')->constrained()->cascadeOnDelete();
            $table->string('bank_code', 10);
            $table->string('bank_name');
            $table->text('account_number');                   // encrypted with Laravel's encrypted cast
            $table->string('account_last4', 4);               // for display without decrypting
            $table->string('account_name');
            $table->boolean('is_default')->default(false);
            $table->timestamp('verified_at')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'is_default']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payout_accounts');
        Schema::dropIfExists('identity_verifications');
    }
};