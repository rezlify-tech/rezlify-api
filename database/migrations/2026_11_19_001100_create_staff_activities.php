<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Everything staff do in the admin: one line per action (approve, reject, suspend, refund, change a
 * setting or a role…), written automatically for every admin change. Read on the Activity page.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('staff_activities', function (Blueprint $table) {
            $table->id();
            $table->foreignUlid('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('action', 60);            // businesses.approve, users.suspend, signed_in…
            $table->string('area', 30);              // businesses, users, ads… (for the filter)
            $table->string('subject_type', 30)->nullable();
            $table->string('subject_id', 40)->nullable();
            $table->string('summary', 500)->nullable();
            $table->string('ip', 45)->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['created_at']);
            $table->index(['user_id', 'created_at']);
            $table->index(['area', 'created_at']);
            $table->index(['subject_type', 'subject_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('staff_activities');
    }
};
