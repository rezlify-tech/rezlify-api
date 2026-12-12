<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('site_galleries', function (Blueprint $table) {
            // The website this project's pictures are shown on, when the owner switches "Show on my website" on. Off by default.
            $table->foreignUlid('showcase_site_id')->nullable()->constrained('sites')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('site_galleries', function (Blueprint $table) {
            $table->dropConstrainedForeignId('showcase_site_id');
        });
    }
};
