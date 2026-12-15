<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** An author can choose one code to show as an offer on their website's book tile. Off for every code until they tick it. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('book_discount_codes', function (Blueprint $table) {
            $table->boolean('show_on_site')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('book_discount_codes', function (Blueprint $table) {
            $table->dropColumn('show_on_site');
        });
    }
};
