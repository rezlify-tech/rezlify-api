<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Contracts: the terms that go with a quote (what's included, what's handed over, by when,
 * how many changes), and when the customer agreed to them by paying.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('bookings', function (Blueprint $table) {
            $table->json('terms')->nullable()->after('invoice_note');
            $table->date('due_on')->nullable()->after('terms');
            $table->timestamp('terms_accepted_at')->nullable()->after('due_on');
        });
    }

    public function down(): void
    {
        Schema::table('bookings', function (Blueprint $table) {
            $table->dropColumn(['terms', 'due_on', 'terms_accepted_at']);
        });
    }
};
