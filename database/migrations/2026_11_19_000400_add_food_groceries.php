<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Food & Groceries: rice, provisions, drinks, fresh and frozen food.
 *  - listings.best_before: packaged food past this date is hidden from buyers automatically.
 *  - categories.is_perishable: fresh and frozen food. Buy now gives buyers a shorter window to
 *    report a problem (food can't wait days in the heat), so they check it when they collect it.
 * The categories themselves come from CategorySeeder (run on every deploy).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('listings', function (Blueprint $table) {
            $table->date('best_before')->nullable()->index();
        });

        Schema::table('categories', function (Blueprint $table) {
            $table->boolean('is_perishable')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('listings', function (Blueprint $table) {
            $table->dropIndex(['best_before']);
            $table->dropColumn('best_before');
        });

        Schema::table('categories', function (Blueprint $table) {
            $table->dropColumn('is_perishable');
        });
    }
};
