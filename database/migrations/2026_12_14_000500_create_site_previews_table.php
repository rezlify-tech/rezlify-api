<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A temporary link to a website that is still being built, so the owner can show it to someone before publishing.
 * Each link shows the draft as it is at the moment it is opened, and stops working at expires_at (an hour at most).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('site_previews', function (Blueprint $table) {
            $table->id();
            $table->foreignUlid('site_id')->constrained()->cascadeOnDelete();
            $table->string('token', 40)->unique();
            $table->timestamp('expires_at')->index();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('site_previews');
    }
};
