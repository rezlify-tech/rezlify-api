<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Products belong to the account, not only to one website: one can wait in the owner's list without a website, and
 * deleting a website leaves its products behind.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('site_products', function (Blueprint $table) {
            $table->foreignUlid('user_id')->nullable()->after('id')->constrained()->cascadeOnDelete();
        });

        DB::statement('UPDATE site_products SET user_id = (SELECT sites.user_id FROM sites WHERE sites.id = site_products.site_id)');

        Schema::table('site_products', function (Blueprint $table) {
            $table->dropForeign(['site_id']);
        });
        Schema::table('site_products', function (Blueprint $table) {
            $table->ulid('site_id')->nullable()->change();
            $table->foreign('site_id')->references('id')->on('sites')->nullOnDelete();
        });
    }

    public function down(): void
    {
        DB::table('site_products')->whereNull('site_id')->delete();

        Schema::table('site_products', function (Blueprint $table) {
            $table->dropForeign(['site_id']);
        });
        Schema::table('site_products', function (Blueprint $table) {
            $table->ulid('site_id')->nullable(false)->change();
            $table->foreign('site_id')->references('id')->on('sites')->cascadeOnDelete();
            $table->dropConstrainedForeignId('user_id');
        });
    }
};
