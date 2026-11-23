<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** "Talk to our experts": requests for a custom website our team builds and hosts. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('site_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignUlid('user_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('shop_id')->nullable()->constrained()->nullOnDelete();
            $table->string('name', 120);
            $table->string('email', 160);
            $table->string('phone', 20)->nullable();
            $table->string('business_name', 120)->nullable();
            $table->json('needs');
            $table->string('budget', 20);
            $table->string('timeline', 20);
            $table->text('details')->nullable();
            $table->string('contact_by', 20)->default('whatsapp');
            $table->string('status', 20)->default('new')->index();
            $table->text('notes')->nullable();
            $table->foreignUlid('handled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('status_changed_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('site_requests');
    }
};
