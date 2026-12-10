<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** A word the owner groups products by ("Shoes", "Bags"). Shops use it for the filter chips above the products. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('site_products', function (Blueprint $table) {
            $table->string('category', 40)->nullable()->after('description');
            $table->index(['site_id', 'category']);
        });
    }

    public function down(): void
    {
        Schema::table('site_products', function (Blueprint $table) {
            $table->dropIndex(['site_id', 'category']);
            $table->dropColumn('category');
        });
    }
};
