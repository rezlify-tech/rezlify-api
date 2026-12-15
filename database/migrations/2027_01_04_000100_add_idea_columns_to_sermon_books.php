<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sermon_books', function (Blueprint $table) {
            if (! Schema::hasColumn('sermon_books', 'ai_brief')) {
                // What the author asked for when the book was started from an idea (JSON text).
                $table->longText('ai_brief')->nullable();
            }
            if (! Schema::hasColumn('sermon_books', 'made_with_ai')) {
                $table->boolean('made_with_ai')->default(false);
            }
        });
    }

    public function down(): void
    {
        Schema::table('sermon_books', function (Blueprint $table) {
            $table->dropColumn(['ai_brief', 'made_with_ai']);
        });
    }
};
