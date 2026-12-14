<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The builder's undo and redo. Before each change to a website's pages, sections or details, the way it was is kept
 * here. "undo" rows go back, "redo" rows go forward.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('site_history', function (Blueprint $table) {
            $table->id();
            $table->foreignUlid('site_id')->constrained()->cascadeOnDelete();
            $table->string('kind', 4);
            $table->string('key', 160)->nullable();
            $table->json('snapshot');
            $table->timestamps();

            $table->index(['site_id', 'kind', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('site_history');
    }
};
