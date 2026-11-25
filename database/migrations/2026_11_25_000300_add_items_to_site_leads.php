<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** "Order by item" requests: what was counted, the estimate, how the job reaches them, and when. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('site_leads', function (Blueprint $table) {
            $table->json('items')->nullable()->after('details');
            // Naira, from the price list when the request was sent (the business confirms the real price).
            $table->unsignedInteger('estimate')->nullable()->after('items');
            $table->boolean('estimate_partial')->default(false)->after('estimate');
            $table->string('handover', 20)->nullable()->after('estimate_partial');
            $table->date('wanted_on')->nullable()->after('handover');
        });
    }

    public function down(): void
    {
        Schema::table('site_leads', function (Blueprint $table) {
            $table->dropColumn(['items', 'estimate', 'estimate_partial', 'handover', 'wanted_on']);
        });
    }
};
