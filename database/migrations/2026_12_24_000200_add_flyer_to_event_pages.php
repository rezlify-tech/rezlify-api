<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The "I will be attending" flyer: the organiser's artwork and where each guest's photo and name go.
        Schema::table('event_pages', function (Blueprint $table) {
            $table->boolean('flyer_on')->default(false);
            $table->string('flyer_path')->nullable();
            $table->json('flyer_config')->nullable();
            $table->unsignedInteger('flyers_made')->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('event_pages', function (Blueprint $table) {
            $table->dropColumn(['flyer_on', 'flyer_path', 'flyer_config', 'flyers_made']);
        });
    }
};
