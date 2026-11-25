<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Requests customers send from a business website's request form ("I need a plumber in Lekki").
 * The business sees them in its dashboard and gets an email for each one.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('site_leads', function (Blueprint $table) {
            $table->id();
            $table->foreignUlid('site_id')->constrained()->cascadeOnDelete();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->string('service', 80)->nullable();
            $table->string('name', 80);
            $table->string('phone', 20);
            $table->string('area', 80)->nullable();
            $table->text('details')->nullable();
            // new → contacted → won | lost; spam hides it.
            $table->string('status', 20)->default('new')->index();
            $table->timestamp('read_at')->nullable();
            $table->timestamp('status_changed_at')->nullable();
            // A one-way hash of the sender's IP (to spot floods), never the IP itself.
            $table->string('ip_hash', 64)->nullable()->index();
            $table->timestamps();
            $table->index(['shop_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('site_leads');
    }
};
