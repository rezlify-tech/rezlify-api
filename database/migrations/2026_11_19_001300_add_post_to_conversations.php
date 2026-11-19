<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A chat can be about a feed post as well as an ad: someone answers "looking for a team of
 * electricians" with a message. One conversation per person per post, like ads.
 * If the post is deleted the chat stays (post_id becomes empty).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('conversations', function (Blueprint $table) {
            $table->char('listing_id', 26)->nullable()->change();
            $table->foreignUlid('post_id')->nullable()->after('listing_id')->constrained()->nullOnDelete();
            $table->unique(['post_id', 'buyer_id']);
        });
    }

    public function down(): void
    {
        Schema::table('conversations', function (Blueprint $table) {
            $table->dropUnique(['post_id', 'buyer_id']);
            $table->dropConstrainedForeignId('post_id');
        });
    }
};
