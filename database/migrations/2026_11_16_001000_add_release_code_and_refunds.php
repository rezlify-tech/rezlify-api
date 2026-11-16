<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            // The buyer's 6-digit code: they give it to the seller once happy with the item. Stored encrypted.
            $table->text('release_code')->nullable()->after('delivery_note');
            $table->unsignedTinyInteger('release_code_attempts')->default(0)->after('release_code');
        });

        Schema::table('payments', function (Blueprint $table) {
            $table->unsignedBigInteger('refunded_amount')->default(0)->after('amount');
            $table->string('refund_reference')->nullable()->after('refunded_amount');
            $table->timestamp('refunded_at')->nullable()->after('paid_at');
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropColumn(['release_code', 'release_code_attempts']);
        });
        Schema::table('payments', function (Blueprint $table) {
            $table->dropColumn(['refunded_amount', 'refund_reference', 'refunded_at']);
        });
    }
};
