<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('site_enquiries', function (Blueprint $table) {
            // The time of day a visitor asked for, like "11:00". Only booking designs ask for it.
            $table->string('wanted_time', 5)->nullable()->after('wanted_on');
        });
    }

    public function down(): void
    {
        Schema::table('site_enquiries', function (Blueprint $table) {
            $table->dropColumn('wanted_time');
        });
    }
};
