<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Sellers pay to show an ad first for some days. Staff set the packages and prices. */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('sponsor_packages')) {
            Schema::create('sponsor_packages', function (Blueprint $table) {
                $table->id();
                $table->unsignedSmallInteger('days');
                $table->unsignedBigInteger('price'); // kobo
                $table->boolean('is_active')->default(true);
                $table->timestamps();
            });
            foreach ([[3, 1000], [7, 2000], [30, 6000]] as [$days, $naira]) {
                DB::table('sponsor_packages')->insert(['days' => $days, 'price' => $naira * 100, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
            }
        }

        if (! Schema::hasTable('sponsor_payments')) {
            Schema::create('sponsor_payments', function (Blueprint $table) {
                $table->id();
                // The record of the money stays if the ad is deleted.
                $table->foreignUlid('listing_id')->nullable()->constrained()->nullOnDelete();
                $table->foreignUlid('user_id')->constrained()->cascadeOnDelete();
                $table->string('title', 160);
                $table->unsignedSmallInteger('days');
                $table->unsignedBigInteger('amount'); // 0 when staff gave it free
                $table->unsignedBigInteger('fees')->default(0);
                $table->string('reference', 40)->unique();
                $table->string('status', 12)->default('pending');
                $table->timestamp('paid_at')->nullable();
                $table->timestamps();
                $table->index(['listing_id', 'status']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('sponsor_payments');
        Schema::dropIfExists('sponsor_packages');
    }
};
