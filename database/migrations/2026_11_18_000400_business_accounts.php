<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Business accounts (shops): an individual applies with photos of their shop, address and
 * optional CAC details; an admin approves or rejects. A shop is: pending, active, rejected or suspended.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('shops', function (Blueprint $table) {
            $table->string('status', 20)->default('pending')->change();
            $table->json('categories')->nullable()->after('description');      // root category slugs they mainly sell
            $table->string('landmark', 120)->nullable()->after('address');      // "Opposite Shoprite, Oba Adesida Road"
            $table->decimal('latitude', 10, 7)->nullable()->after('landmark');  // pinned while standing in the shop
            $table->decimal('longitude', 10, 7)->nullable()->after('latitude');
            $table->string('opening_hours', 120)->nullable()->after('longitude');
            $table->string('cac_document_path')->nullable()->after('cac_number'); // private: admins only
            $table->timestamp('cac_verified_at')->nullable()->after('cac_document_path');
            $table->string('rejection_reason', 500)->nullable()->after('status');
            $table->timestamp('submitted_at')->nullable();
            $table->timestamp('approved_at')->nullable();
            $table->foreignUlid('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('subscription_ends_at')->nullable()->index();      // used from piece 4
            $table->index('status');
        });

        Schema::create('shop_photos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->string('path');
            $table->unsignedInteger('width')->nullable();
            $table->unsignedInteger('height')->nullable();
            $table->boolean('is_cover')->default(false);
            $table->boolean('is_storefront')->default(false);
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('shop_photos');
        Schema::table('shops', function (Blueprint $table) {
            $table->dropConstrainedForeignId('reviewed_by');
            $table->dropIndex(['status']);
            $table->dropColumn([
                'categories', 'landmark', 'latitude', 'longitude', 'opening_hours', 'cac_document_path',
                'cac_verified_at', 'rejection_reason', 'submitted_at', 'approved_at', 'subscription_ends_at',
            ]);
        });
    }
};
