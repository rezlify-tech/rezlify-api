<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** What visitors send through the forms on websites made with Rezlify AI. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('rezai_enquiries', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('hosted_site_id')->constrained()->cascadeOnDelete();
            $table->string('form', 60);
            $table->json('fields');
            $table->string('ip_hash', 64);
            $table->timestamp('read_at')->nullable();
            $table->timestamps();
            $table->index(['hosted_site_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('rezai_enquiries');
    }
};
