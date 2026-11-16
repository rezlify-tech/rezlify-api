<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('messages', function (Blueprint $table) {
            // The message this one replies to (quoted above it).
            $table->foreignId('reply_to_id')->nullable()->after('sender_id')->constrained('messages')->nullOnDelete();
            // "Deleted for everyone": hidden from both people, but kept for reports and disputes.
            $table->timestamp('unsent_at')->nullable()->after('flagged');
        });
    }

    public function down(): void
    {
        Schema::table('messages', function (Blueprint $table) {
            $table->dropConstrainedForeignId('reply_to_id');
            $table->dropColumn('unsent_at');
        });
    }
};
