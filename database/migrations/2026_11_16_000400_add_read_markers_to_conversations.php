<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Track "read up to" by message ID instead of time, so a message sent in the same
 * second someone opens the chat is never missed.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('conversations', function (Blueprint $table) {
            $table->unsignedBigInteger('last_message_id')->nullable()->after('last_message_at');
            $table->unsignedBigInteger('buyer_last_read_id')->nullable()->after('buyer_read_at');
            $table->unsignedBigInteger('seller_last_read_id')->nullable()->after('seller_read_at');
        });

        // Fill in for any conversations that already exist.
        DB::table('conversations')->orderBy('id')->each(function ($c) {
            $last = DB::table('messages')->where('conversation_id', $c->id)->max('id');
            DB::table('conversations')->where('id', $c->id)->update([
                'last_message_id' => $last,
                'buyer_last_read_id' => $c->buyer_read_at ? $last : null,
                'seller_last_read_id' => $c->seller_read_at ? $last : null,
            ]);
        });
    }

    public function down(): void
    {
        Schema::table('conversations', function (Blueprint $table) {
            $table->dropColumn(['last_message_id', 'buyer_last_read_id', 'seller_last_read_id']);
        });
    }
};
