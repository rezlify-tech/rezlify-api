<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mail_campaigns', function (Blueprint $table) {
            $table->id();
            $table->string('name', 120);
            $table->string('subject', 150);
            $table->string('preheader', 150)->nullable();
            $table->string('template', 20)->default('note');
            $table->string('audience', 20)->default('me');
            $table->json('options')->nullable();
            $table->json('blocks')->nullable();
            $table->string('status', 12)->default('draft')->index();
            $table->timestamp('send_at')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->string('created_by', 26)->nullable();
            $table->timestamps();
        });

        Schema::create('mail_recipients', function (Blueprint $table) {
            $table->id();
            $table->foreignId('campaign_id')->constrained('mail_campaigns')->cascadeOnDelete();
            $table->string('user_id', 26)->nullable();
            $table->string('email', 190);
            $table->string('name', 120)->nullable();
            $table->string('status', 10)->default('queued');
            $table->string('error', 190)->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->unique(['campaign_id', 'user_id']);
            $table->index(['campaign_id', 'status']);
            $table->index('sent_at');
        });

        Schema::table('users', function (Blueprint $table) {
            $table->timestamp('marketing_unsubscribed_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('marketing_unsubscribed_at');
        });
        Schema::dropIfExists('mail_recipients');
        Schema::dropIfExists('mail_campaigns');
    }
};
