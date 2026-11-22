<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Online delivery: the work handed over through Rezlify (files and links), and the customer's
 * answer: accepted, or changes asked for (counted against the rounds of changes agreed).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('booking_deliveries', function (Blueprint $table) {
            $table->id();
            $table->foreignUlid('booking_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('number');
            $table->text('message')->nullable();
            $table->json('links')->nullable();
            $table->string('status', 20)->default('submitted');
            $table->text('response')->nullable();
            $table->timestamp('responded_at')->nullable();
            $table->timestamps();
            $table->unique(['booking_id', 'number']);
        });

        // Files are uploaded straight to the API first (big files can't go through the website),
        // then attached when the provider hands over. Unattached ones are cleared after a day.
        Schema::create('booking_delivery_files', function (Blueprint $table) {
            $table->id();
            $table->foreignUlid('booking_id')->constrained()->cascadeOnDelete();
            $table->foreignId('booking_delivery_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignUlid('uploaded_by')->constrained('users')->cascadeOnDelete();
            $table->string('path');
            $table->string('name', 160);
            $table->unsignedBigInteger('size');
            $table->string('mime', 120)->nullable();
            $table->timestamp('created_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('booking_delivery_files');
        Schema::dropIfExists('booking_deliveries');
    }
};
