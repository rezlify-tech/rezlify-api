<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A chat can be about a business website: a visitor taps "Chat on Rezlify" on a shop or service site and
 * writes to its owner. One conversation per person per website. If the website is deleted the chat stays.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('conversations', function (Blueprint $table) {
            $table->foreignUlid('site_id')->nullable()->after('post_id')->constrained()->nullOnDelete();
            $table->unique(['site_id', 'buyer_id']);
        });
    }

    public function down(): void
    {
        Schema::table('conversations', function (Blueprint $table) {
            $table->dropUnique(['site_id', 'buyer_id']);
            $table->dropConstrainedForeignId('site_id');
        });
    }
};
