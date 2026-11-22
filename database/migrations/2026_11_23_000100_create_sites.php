<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Business webpages: name.rezlify.com (and later their own domain), built from what the business
 * already has on Rezlify. Every change to the page is checked by our team before it goes live;
 * the approved version stays up meanwhile. A paid subscription keeps it public.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sites', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignId('shop_id')->unique()->constrained()->cascadeOnDelete();

            // The address in use (name.rezlify.com). Held for a while before the first submission.
            $table->string('name', 30)->nullable()->unique();
            $table->timestamp('name_held_until')->nullable();
            // A new name waiting for review, and the old one (forwards for a while after a change).
            $table->string('requested_name', 30)->nullable()->unique();
            $table->string('previous_name', 30)->nullable()->unique();
            $table->timestamp('previous_name_until')->nullable();

            // What the owner is editing, what's waiting for review, and what the public sees.
            $table->json('draft');
            $table->json('submitted')->nullable();
            $table->json('published')->nullable();

            // none | in_review | rejected (the latest decision about the submitted version)
            $table->string('review_status', 12)->default('none')->index();
            $table->string('review_note', 500)->nullable();
            $table->timestamp('submitted_at')->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->foreignUlid('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('published_at')->nullable();

            // Paid until (inclusive, Lagos date). Public only while paid, approved and not suspended.
            $table->date('paid_until')->nullable()->index();
            $table->timestamp('reminded_at')->nullable();

            // Private preview links (15 minutes).
            $table->string('preview_token', 64)->nullable()->unique();
            $table->timestamp('preview_expires_at')->nullable();

            // Their own domain (connected in a later step).
            $table->string('custom_domain', 120)->nullable()->unique();
            $table->timestamp('domain_verified_at')->nullable();

            $table->timestamp('suspended_at')->nullable();
            $table->string('suspended_reason', 300)->nullable();
            $table->timestamps();
        });

        Schema::create('site_payments', function (Blueprint $table) {
            $table->id();
            $table->foreignUlid('site_id')->constrained()->cascadeOnDelete();
            $table->string('status', 12)->default('requested')->index();
            $table->unsignedInteger('amount_naira');
            $table->unsignedTinyInteger('months');
            $table->string('payer_name', 120)->nullable();
            $table->string('note', 300)->nullable();
            $table->date('period_ends_on')->nullable();
            $table->foreignUlid('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('site_payments');
        Schema::dropIfExists('sites');
    }
};
