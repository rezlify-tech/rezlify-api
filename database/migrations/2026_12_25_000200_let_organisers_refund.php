<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The organiser chooses whether buyers may ask for their money back, and answers each request. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('event_pages', function (Blueprint $table) {
            $table->boolean('refunds')->default(false);
            $table->unsignedTinyInteger('refund_days')->default(3);
            $table->timestamp('refunded_all_at')->nullable();
        });
        Schema::table('event_orders', function (Blueprint $table) {
            // What the buyer was promised when they paid. Empty: they can't ask.
            $table->unsignedTinyInteger('refund_days')->nullable();
            $table->timestamp('refund_requested_at')->nullable();
            $table->string('refund_reason', 300)->nullable();
            $table->timestamp('refund_declined_at')->nullable();
            $table->unsignedBigInteger('refund_amount')->nullable();
        });
        Schema::table('event_registrations', function (Blueprint $table) {
            $table->timestamp('cancelled_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('event_pages', function (Blueprint $table) {
            $table->dropColumn(['refunds', 'refund_days', 'refunded_all_at']);
        });
        Schema::table('event_orders', function (Blueprint $table) {
            $table->dropColumn(['refund_days', 'refund_requested_at', 'refund_reason', 'refund_declined_at', 'refund_amount']);
        });
        Schema::table('event_registrations', function (Blueprint $table) {
            $table->dropColumn('cancelled_at');
        });
    }
};
