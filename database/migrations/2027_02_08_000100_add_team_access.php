<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('team_members', function (Blueprint $table) {
            $table->id();
            $table->foreignUlid('owner_id')->constrained('users')->cascadeOnDelete();
            $table->string('email', 190);
            $table->foreignUlid('user_id')->nullable()->constrained('users')->cascadeOnDelete();
            $table->string('role', 10);
            $table->timestamp('accepted_at')->nullable();
            $table->timestamps();
            $table->unique(['owner_id', 'email']);
            $table->index('email');
        });
        Schema::table('users', function (Blueprint $table) {
            $table->boolean('two_step')->default(false);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('team_members');
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('two_step');
        });
    }
};
