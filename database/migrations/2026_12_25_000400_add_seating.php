<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('event_ticket_types', function (Blueprint $table) {
            $table->string('seating', 10)->nullable();
            $table->json('seat_plan')->nullable();
        });

        Schema::table('event_registrations', function (Blueprint $table) {
            $table->unsignedInteger('seat_no')->nullable();
            $table->string('seat_label', 80)->nullable();
            // One seat, one person. Refunded tickets give their number back (null).
            $table->unique(['event_ticket_type_id', 'seat_no']);
        });
    }

    public function down(): void
    {
        Schema::table('event_registrations', function (Blueprint $table) {
            $table->dropUnique(['event_ticket_type_id', 'seat_no']);
            $table->dropColumn(['seat_no', 'seat_label']);
        });

        Schema::table('event_ticket_types', function (Blueprint $table) {
            $table->dropColumn(['seating', 'seat_plan']);
        });
    }
};
