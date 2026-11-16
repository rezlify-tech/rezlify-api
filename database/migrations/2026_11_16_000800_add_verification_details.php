<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('identity_verifications', function (Blueprint $table) {
            // A one-way fingerprint of the BVN/NIN (HMAC with the app key): lets us stop the same
            // BVN being used on two accounts without ever storing the number itself.
            $table->string('id_hash', 64)->nullable()->after('id_last4')->index();
            // Official names from the BVN/NIN record, used to check the bank account is in their name.
            $table->string('first_name')->nullable()->after('name_on_record');
            $table->string('middle_name')->nullable()->after('first_name');
            $table->string('last_name')->nullable()->after('middle_name');
            $table->decimal('selfie_score', 5, 2)->nullable()->after('last_name');
        });

        Schema::table('payout_accounts', function (Blueprint $table) {
            $table->string('provider_reference')->nullable()->after('account_name');
        });
    }

    public function down(): void
    {
        Schema::table('identity_verifications', function (Blueprint $table) {
            $table->dropIndex(['id_hash']);
            $table->dropColumn(['id_hash', 'first_name', 'middle_name', 'last_name', 'selfie_score']);
        });
        Schema::table('payout_accounts', function (Blueprint $table) {
            $table->dropColumn('provider_reference');
        });
    }
};
