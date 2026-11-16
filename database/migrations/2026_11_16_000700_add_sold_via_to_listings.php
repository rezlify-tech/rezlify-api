<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('listings', function (Blueprint $table) {
            // Where the seller says it sold: "rezlify" or "elsewhere". With published_at and sold_at,
            // this gives a real "time to sell" per kind of item.
            $table->string('sold_via', 20)->nullable()->after('sold_at');
        });
    }

    public function down(): void
    {
        Schema::table('listings', function (Blueprint $table) {
            $table->dropColumn('sold_via');
        });
    }
};
