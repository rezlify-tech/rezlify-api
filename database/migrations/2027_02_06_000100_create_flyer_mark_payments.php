<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** An organiser may pay once to take "Made with Rezlify" off the "I will be attending" pictures of one event. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('event_pages', function (Blueprint $table) {
            $table->timestamp('flyer_clean_at')->nullable();
        });

        Schema::create('flyer_mark_payments', function (Blueprint $table) {
            $table->id();
            // The record of the money stays if the event is deleted.
            $table->foreignUlid('event_page_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignUlid('user_id')->constrained()->cascadeOnDelete();
            $table->string('title', 160);
            $table->unsignedBigInteger('amount');
            $table->unsignedBigInteger('fees')->default(0);
            $table->string('reference', 40)->unique();
            $table->string('status', 12)->default('pending');
            $table->timestamp('paid_at')->nullable();
            $table->timestamps();

            $table->index(['event_page_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('flyer_mark_payments');
        Schema::table('event_pages', function (Blueprint $table) {
            $table->dropColumn('flyer_clean_at');
        });
    }
};
