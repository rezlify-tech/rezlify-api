<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * More room for a client project: a pack (for example 300 pictures) paid for on Paystack and good for a set time.
 * site_galleries.photo_limit is what the project holds while the pack is active; limit_expires_at is when it ends
 * (null: no pack, or an older limit set by hand that never ends). The purchases are kept as the record of what was paid.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('site_galleries', function (Blueprint $table) {
            $table->timestamp('limit_expires_at')->nullable()->after('photo_limit');
        });

        Schema::create('site_gallery_purchases', function (Blueprint $table) {
            $table->id();
            $table->foreignUlid('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('site_gallery_id')->nullable()->constrained('site_galleries')->nullOnDelete();
            $table->string('pack_key', 20);
            $table->unsignedInteger('photos');
            $table->unsignedSmallInteger('months');
            $table->unsignedBigInteger('amount');
            $table->unsignedBigInteger('fees')->default(0);
            $table->string('reference', 40)->unique();
            $table->string('status', 12)->default('pending');
            $table->timestamp('paid_at')->nullable();
            $table->timestamp('valid_until')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'created_at']);
            $table->index('site_gallery_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('site_gallery_purchases');
        Schema::table('site_galleries', function (Blueprint $table) {
            $table->dropColumn('limit_expires_at');
        });
    }
};
