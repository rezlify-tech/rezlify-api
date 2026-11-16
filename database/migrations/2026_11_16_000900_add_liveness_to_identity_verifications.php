<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('identity_verifications', function (Blueprint $table) {
            // 0–100: how sure the provider is that the selfie is a live person (not a photo of a photo or a screen).
            $table->decimal('liveness_score', 5, 2)->nullable()->after('selfie_score');
        });
    }

    public function down(): void
    {
        Schema::table('identity_verifications', function (Blueprint $table) {
            $table->dropColumn('liveness_score');
        });
    }
};
