<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Rezlify AI credits: the free ones used each day, the monthly plans, and what each build took. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ai_top_ups', fn (Blueprint $table) => $table->string('kind', 10)->nullable());
        Schema::table('rezai_projects', fn (Blueprint $table) => $table->json('charge')->nullable());

        Schema::create('rezai_free_uses', function (Blueprint $table) {
            $table->id();
            $table->foreignUlid('user_id')->constrained()->cascadeOnDelete();
            $table->date('day');
            $table->unsignedInteger('used')->default(0);
            $table->unique(['user_id', 'day']);
        });

        Schema::create('rezai_plans', function (Blueprint $table) {
            $table->id();
            $table->foreignUlid('user_id')->unique()->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('amount');
            $table->unsignedSmallInteger('credits');
            $table->timestamp('renews_at');
            $table->boolean('renews')->default(false);
            $table->text('authorization')->nullable();
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->timestamp('tried_at')->nullable();
            $table->timestamp('reminded_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamps();
            $table->index(['renews', 'renews_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('rezai_plans');
        Schema::dropIfExists('rezai_free_uses');
        Schema::table('rezai_projects', fn (Blueprint $table) => $table->dropColumn('charge'));
        Schema::table('ai_top_ups', fn (Blueprint $table) => $table->dropColumn('kind'));
    }
};
