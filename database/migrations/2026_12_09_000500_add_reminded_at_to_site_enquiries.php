<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('site_enquiries', function (Blueprint $table) {
            // When the owner was reminded. One reminder per enquiry, never more.
            $table->timestamp('reminded_at')->nullable()->after('status_changed_at');
        });
    }

    public function down(): void
    {
        Schema::table('site_enquiries', function (Blueprint $table) {
            $table->dropColumn('reminded_at');
        });
    }
};
