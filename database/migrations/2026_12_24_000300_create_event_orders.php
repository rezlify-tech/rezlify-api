<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // One transfer to an organiser, covering many ticket sales.
        Schema::create('event_payouts', function (Blueprint $table) {
            $table->id();
            $table->foreignUlid('event_page_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('user_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('payout_account_id')->nullable();
            $table->unsignedBigInteger('amount');
            $table->string('provider_reference', 100)->nullable()->index();
            $table->string('status', 12);
            $table->string('failure_reason')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamps();
        });

        // A paid ticket. The registration (and its ticket code) is only made once the money is confirmed.
        Schema::create('event_orders', function (Blueprint $table) {
            $table->id();
            $table->foreignUlid('event_page_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('event_ticket_type_id')->nullable();
            $table->unsignedBigInteger('event_registration_id')->nullable();
            $table->unsignedBigInteger('event_payout_id')->nullable()->index();
            $table->string('name', 80);
            $table->string('email', 160);
            $table->string('phone', 20)->nullable();
            $table->json('answers')->nullable();
            $table->boolean('wants_updates')->default(false);
            $table->string('reference', 40)->unique();
            $table->unsignedBigInteger('amount');
            $table->unsignedBigInteger('provider_fee')->default(0);
            $table->unsignedBigInteger('rezlify_fee')->default(0);
            $table->unsignedBigInteger('organiser_amount')->default(0);
            $table->string('status', 12)->default('pending');
            $table->timestamp('paid_at')->nullable();
            $table->timestamp('release_at')->nullable();
            $table->timestamp('refunded_at')->nullable();
            $table->timestamps();

            $table->index(['event_page_id', 'status']);
            $table->index(['status', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('event_orders');
        Schema::dropIfExists('event_payouts');
    }
};
