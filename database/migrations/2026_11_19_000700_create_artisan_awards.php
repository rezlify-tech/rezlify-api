<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Winners: the No. 1 artisan for each trade in each town, state and Nigeria, locked in when a
 * month (or year) ends. Staff send gifts from the admin page and record it here.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('artisan_awards', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->string('trade', 40);
            $table->string('level', 10);                 // town | state | nigeria
            $table->string('place_key', 20);             // town:12 | state:5 | ng
            $table->string('place_name', 80);            // Akure | Ondo | Nigeria
            $table->string('period_kind', 5);            // month | year
            $table->string('period', 7);                 // 2026-11 | 2026
            $table->unsignedTinyInteger('rank')->default(1);
            $table->unsignedInteger('stars');
            $table->string('gift_status', 10)->default('waiting'); // waiting | sent | skipped
            $table->string('gift_note', 500)->nullable();
            $table->timestamp('gift_at')->nullable();
            $table->foreignUlid('gift_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['trade', 'place_key', 'period', 'rank']);
            $table->index(['period', 'level']);
            $table->index(['shop_id', 'period']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('artisan_awards');
    }
};
