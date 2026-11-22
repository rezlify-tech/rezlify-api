<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Packages: ready-made offers a business sells at a fixed price ("Logo starter: ₦25,000, 3 days,
 * 2 changes"). Buying one makes a booking that's already quoted, so the customer pays straight away.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('service_packages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->string('trade', 40);
            $table->string('title', 80);
            $table->text('description');
            $table->json('includes');
            $table->unsignedInteger('price_naira');
            $table->unsignedSmallInteger('delivery_days');
            $table->unsignedTinyInteger('revisions')->default(0);
            $table->boolean('active')->default(true);
            $table->unsignedTinyInteger('sort_order')->default(0);
            $table->timestamps();
            $table->index(['shop_id', 'active', 'sort_order']);
        });

        Schema::table('bookings', function (Blueprint $table) {
            $table->foreignId('service_package_id')->nullable()->after('shop_id')->constrained()->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('bookings', function (Blueprint $table) {
            $table->dropConstrainedForeignId('service_package_id');
        });
        Schema::dropIfExists('service_packages');
    }
};
