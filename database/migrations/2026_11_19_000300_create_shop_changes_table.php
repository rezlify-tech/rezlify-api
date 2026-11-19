<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Editing an approved business. Small things (description, hours, photos…) change straight away.
 * Bigger ones (name, a new address, trades, the storefront photo, CAC) wait here for staff;
 * the page keeps showing the old version until they're approved.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('shop_changes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->string('status', 20)->default('pending')->index(); // pending | approved | rejected | withdrawn
            $table->json('changes');                                    // name, location, trades, storefront_photo_id, cac
            $table->text('reason')->nullable();                         // why staff said no
            $table->foreignUlid('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('submitted_at')->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamps();

            $table->index(['shop_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('shop_changes');
    }
};
