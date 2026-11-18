<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Why a chat message got a safety warning (pay_first, outside_payment, third_party_account,
 * upfront_fee, fake_payment_proof, off_platform_contact). The website shows a matching tip
 * to the person who received it. Null with flagged=true means an older, general warning.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('messages', function (Blueprint $table) {
            $table->string('safety_code', 30)->nullable()->after('flagged');
        });
    }

    public function down(): void
    {
        Schema::table('messages', fn (Blueprint $table) => $table->dropColumn('safety_code'));
    }
};
