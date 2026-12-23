<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** People who made an "I will be attending" flyer without registering. Their photo is never sent. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('event_flyer_guests', function (Blueprint $table) {
            $table->id();
            $table->foreignUlid('event_page_id')->constrained()->cascadeOnDelete();
            $table->string('name', 80);
            $table->string('email', 160)->nullable();
            $table->string('phone', 20)->nullable();
            $table->unsignedInteger('times')->default(1);
            $table->timestamps();

            $table->index(['event_page_id', 'name']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('event_flyer_guests');
    }
};
