<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** The recipe of a logo made in the builder (icon, colours, fonts), so Edit can open it again. */
    public function up(): void
    {
        Schema::table('sites', function (Blueprint $table) {
            $table->json('logo_spec')->nullable()->after('logo_path');
        });
    }

    public function down(): void
    {
        Schema::table('sites', function (Blueprint $table) {
            $table->dropColumn('logo_spec');
        });
    }
};
