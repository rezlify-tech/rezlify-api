<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** A business may have several websites (up to five), so the one-website-per-business rule goes. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sites', function (Blueprint $table) {
            // The foreign key needs an index of its own before the unique one can go.
            $table->index('shop_id', 'sites_shop_id_index');
            $table->dropUnique('sites_shop_id_unique');
        });
    }

    public function down(): void
    {
        Schema::table('sites', function (Blueprint $table) {
            $table->unique('shop_id', 'sites_shop_id_unique');
            $table->dropIndex('sites_shop_id_index');
        });
    }
};
