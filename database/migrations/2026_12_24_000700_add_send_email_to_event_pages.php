<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('event_pages', fn (Blueprint $table) => $table->boolean('send_email')->default(true));
        // Forms don't ask for an email address, so theirs starts off.
        DB::table('event_pages')->where('kind', 'form')->update(['send_email' => false]);
    }

    public function down(): void
    {
        Schema::table('event_pages', fn (Blueprint $table) => $table->dropColumn('send_email'));
    }
};
