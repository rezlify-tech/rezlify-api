<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Category-specific forms:
 * - categories.conditions: which conditions make sense here and what to call them
 *   (clothes: "Thrift / okrika" instead of "Refurbished"). Null means the standard list.
 * - category_attributes.show_when: show a detail only for some answers to another detail
 *   (shoe size only when Type is Shoes). Null means always shown.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('categories', function (Blueprint $table) {
            $table->json('conditions')->nullable()->after('icon');
        });

        Schema::table('category_attributes', function (Blueprint $table) {
            $table->json('show_when')->nullable()->after('options');
        });
    }

    public function down(): void
    {
        Schema::table('category_attributes', fn (Blueprint $table) => $table->dropColumn('show_when'));
        Schema::table('categories', fn (Blueprint $table) => $table->dropColumn('conditions'));
    }
};
