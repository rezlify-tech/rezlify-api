<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('sites', 'card_fee_payer')) {
            Schema::table('sites', function (Blueprint $table) {
                // customer | business. Empty: follows the admin setting for everyone.
                $table->string('card_fee_payer', 10)->nullable();
            });
        }
        if (! Schema::hasColumn('site_orders', 'online_fee')) {
            Schema::table('site_orders', function (Blueprint $table) {
                // What the customer paid on top, for the card fee, in kobo.
                $table->unsignedBigInteger('online_fee')->default(0);
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('sites', 'card_fee_payer')) {
            Schema::table('sites', fn (Blueprint $table) => $table->dropColumn('card_fee_payer'));
        }
        if (Schema::hasColumn('site_orders', 'online_fee')) {
            Schema::table('site_orders', fn (Blueprint $table) => $table->dropColumn('online_fee'));
        }
    }
};
