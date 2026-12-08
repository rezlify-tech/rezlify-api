<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Messages visitors send from a business website's enquiry form ("I'd like to book a haircut on Saturday").
 * The business gets an email for each one. status: new → contacted → won | lost.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('site_enquiries', function (Blueprint $table) {
            $table->id();
            $table->foreignUlid('site_id')->constrained()->cascadeOnDelete();
            $table->string('service', 80)->nullable();
            $table->string('name', 80);
            $table->string('phone', 20);
            $table->string('email')->nullable();
            $table->date('wanted_on')->nullable();
            $table->text('details')->nullable();
            $table->string('status', 20)->default('new');
            $table->timestamp('read_at')->nullable();
            $table->timestamp('status_changed_at')->nullable();
            // A one-way hash of the sender's address, to spot floods. Never the address itself.
            $table->string('ip_hash', 64)->nullable();
            $table->timestamps();

            $table->index(['site_id', 'status', 'created_at']);
            $table->index(['site_id', 'ip_hash', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('site_enquiries');
    }
};
