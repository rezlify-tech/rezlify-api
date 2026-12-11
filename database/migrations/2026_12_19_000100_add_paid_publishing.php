<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Paying to publish. A website goes live for 6 months for a fee paid on Paystack, and goes offline after a few days of grace
 * when the time is up. Accounts marked publishing_free (the Rezlify team's test accounts) publish without paying.
 *
 * Everyone who already owns a website when this runs is marked free, so nothing already live goes offline.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('users', 'publishing_free')) {
            Schema::table('users', function (Blueprint $table) {
                $table->boolean('publishing_free')->default(false);
            });
        }

        // paid_until already exists on sites (a date): the last day the website stays live.
        // suspended_reason may already exist too: "expired" means the 6 months ran out and paying brings it back. Anything else is ours to lift.
        Schema::table('sites', function (Blueprint $table) {
            if (! Schema::hasColumn('sites', 'suspended_reason')) {
                $table->string('suspended_reason', 20)->nullable();
            }
            if (! Schema::hasColumn('sites', 'publish_reminder')) {
                $table->string('publish_reminder', 40)->nullable();
            }
            if (! Schema::hasColumn('sites', 'paid_until')) {
                $table->date('paid_until')->nullable();
            }
        });

        Schema::create('site_publish_payments', function (Blueprint $table) {
            $table->id();
            $table->foreignUlid('user_id')->constrained()->cascadeOnDelete();
            // The websites this payment is for, as a list of ids.
            $table->json('site_ids');
            $table->unsignedSmallInteger('months');
            $table->unsignedBigInteger('amount');
            $table->unsignedBigInteger('fees')->default(0);
            $table->string('reference', 40)->unique();
            $table->string('status', 12)->default('pending');
            $table->timestamp('paid_at')->nullable();
            $table->timestamps();
        });

        DB::table('users')->whereIn('id', DB::table('sites')->select('user_id'))->update(['publishing_free' => true]);
    }

    public function down(): void
    {
        Schema::dropIfExists('site_publish_payments');

        // suspended_reason and paid_until may have been there before this migration, so only the column we always add goes.
        Schema::table('sites', function (Blueprint $table) {
            $table->dropColumn('publish_reminder');
        });

        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('publishing_free');
        });
    }
};
