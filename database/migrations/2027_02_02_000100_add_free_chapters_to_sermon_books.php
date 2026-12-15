<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sermon_books', function (Blueprint $table) {
            // null = the whole book can be read with the link. A number = only that many chapters, from the first.
            $table->unsignedSmallInteger('free_chapters')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('sermon_books', function (Blueprint $table) {
            $table->dropColumn('free_chapters');
        });
    }
};
