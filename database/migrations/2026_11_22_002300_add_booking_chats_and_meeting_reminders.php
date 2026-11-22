<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Project chats: one conversation per booking, between the customer and the artisan,
 * where they talk it through, get quotes and set up meetings before agreeing.
 * Meeting reminders: when each reminder went out, so it's sent once.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('conversations', function (Blueprint $table) {
            $table->foreignUlid('booking_id')->nullable()->after('post_id')->unique()->constrained()->cascadeOnDelete();
        });

        Schema::table('meetings', function (Blueprint $table) {
            // The morning of the day (for meetings made a day or more ahead) and shortly before.
            $table->timestamp('day_reminded_at')->nullable()->after('scheduled_for');
            $table->timestamp('soon_reminded_at')->nullable()->after('day_reminded_at');
        });
    }

    public function down(): void
    {
        Schema::table('meetings', function (Blueprint $table) {
            $table->dropColumn(['day_reminded_at', 'soon_reminded_at']);
        });

        Schema::table('conversations', function (Blueprint $table) {
            $table->dropConstrainedForeignId('booking_id');
        });
    }
};
