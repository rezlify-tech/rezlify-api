<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Business details saved once and reused when building with Rezlify AI. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('rezai_profiles', fn (Blueprint $table) => $table->json('business')->nullable());
    }

    public function down(): void
    {
        Schema::table('rezai_profiles', fn (Blueprint $table) => $table->dropColumn('business'));
    }
};
