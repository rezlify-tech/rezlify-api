<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lawyers: a profile on an approved business page, listed in the Lawyers directory.
 * Our team checks the Supreme Court enrolment number and call-to-bar certificate. The lawyer
 * pays a flat fee for a listing period (no bookings, no share of legal fees, nothing charged
 * to clients). listed_until is when the paid period ends.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('lawyer_profiles', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('enrolment_number', 30);
            $table->unsignedSmallInteger('call_year');
            $table->string('nba_branch', 80);
            $table->string('firm', 120)->nullable();
            $table->json('practice_areas');
            $table->json('languages')->nullable();
            $table->json('consults');                       // in_person, online
            $table->string('certificate_path');             // private disk, staff only
            $table->string('status', 20)->default('pending'); // pending | approved | rejected
            $table->string('reason', 300)->nullable();
            $table->foreignUlid('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->date('listed_until')->nullable();
            $table->timestamp('reminded_at')->nullable();
            $table->timestamps();

            $table->index(['status', 'listed_until']);
            $table->index('enrolment_number');
        });

        Schema::create('lawyer_payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('lawyer_profile_id')->constrained()->cascadeOnDelete();
            $table->string('status', 20)->default('requested'); // requested | confirmed | declined
            $table->unsignedInteger('amount_naira');
            $table->unsignedTinyInteger('months');
            $table->string('payer_name', 120)->nullable();
            $table->string('note', 300)->nullable();
            $table->date('period_ends_on')->nullable();
            $table->foreignUlid('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->timestamps();

            $table->index(['status', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('lawyer_payments');
        Schema::dropIfExists('lawyer_profiles');
    }
};
