<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('sites', 'online_payments')) {
            Schema::table('sites', function (Blueprint $table) {
                // null or true: customers can pay online (once there is a bank account). false: the owner switched it off.
                $table->boolean('online_payments')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('sites', 'online_payments')) {
            Schema::table('sites', fn (Blueprint $table) => $table->dropColumn('online_payments'));
        }
    }
};
