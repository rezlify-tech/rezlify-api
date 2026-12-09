<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Websites and galleries belong to the person's account, not to a business page.
 * A website may still point at the business page it was made from, and a gallery at the website it was made through,
 * but neither is needed any more. Everything that exists today is given its owner first, so nothing changes for it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sites', function (Blueprint $table) {
            $table->foreignUlid('user_id')->nullable()->after('id')->constrained()->cascadeOnDelete();
        });
        DB::table('sites')->whereNull('user_id')->update([
            'user_id' => DB::raw('(select shops.user_id from shops where shops.id = sites.shop_id)'),
        ]);
        Schema::table('sites', fn (Blueprint $table) => $table->dropForeign(['shop_id']));
        Schema::table('sites', fn (Blueprint $table) => $table->unsignedBigInteger('shop_id')->nullable()->change());
        // Taking a business page away no longer takes the website with it.
        Schema::table('sites', fn (Blueprint $table) => $table->foreign('shop_id')->references('id')->on('shops')->nullOnDelete());

        Schema::table('site_galleries', function (Blueprint $table) {
            $table->foreignUlid('user_id')->nullable()->after('id')->constrained()->cascadeOnDelete();
        });
        DB::table('site_galleries')->whereNull('user_id')->update([
            'user_id' => DB::raw('(select sites.user_id from sites where sites.id = site_galleries.site_id)'),
        ]);
        Schema::table('site_galleries', fn (Blueprint $table) => $table->dropForeign(['site_id']));
        Schema::table('site_galleries', fn (Blueprint $table) => $table->char('site_id', 26)->nullable()->change());
        // Deleting a website keeps the projects, which are the photographer's own.
        Schema::table('site_galleries', function (Blueprint $table) {
            $table->foreign('site_id')->references('id')->on('sites')->nullOnDelete();
            $table->index(['user_id', 'created_at']);
        });
    }

    /** Takes the owner columns away again. The two link columns stay optional, because rows without a link may exist by now. */
    public function down(): void
    {
        Schema::table('site_galleries', function (Blueprint $table) {
            $table->dropIndex(['user_id', 'created_at']);
            $table->dropConstrainedForeignId('user_id');
        });
        Schema::table('sites', fn (Blueprint $table) => $table->dropConstrainedForeignId('user_id'));
    }
};
