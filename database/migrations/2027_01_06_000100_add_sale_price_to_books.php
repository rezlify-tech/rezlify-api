<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** An author can put a price (whole naira) on a published book; a reader who pays gets a private download link. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sermon_books', function (Blueprint $table) {
            $table->unsignedInteger('sale_price')->nullable();
        });
        Schema::table('book_sales', function (Blueprint $table) {
            $table->string('download_token', 40)->nullable()->unique();
        });
    }

    public function down(): void
    {
        Schema::table('book_sales', function (Blueprint $table) {
            $table->dropUnique(['download_token']);
            $table->dropColumn('download_token');
        });
        Schema::table('sermon_books', function (Blueprint $table) {
            $table->dropColumn('sale_price');
        });
    }
};
