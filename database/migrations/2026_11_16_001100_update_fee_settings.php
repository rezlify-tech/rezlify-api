<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/** Buy now fee: 1.5% of the price, capped at ₦3,000. Only affects orders placed from now on. */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['fee_percent' => '1.5', 'fee_cap_naira' => '3000'] as $key => $value) {
            DB::table('settings')->updateOrInsert(['key' => $key], ['value' => $value, 'updated_at' => now(), 'created_at' => now()]);
        }
        Cache::forget('settings');
    }

    public function down(): void
    {
        DB::table('settings')->where('key', 'fee_percent')->update(['value' => '2.5', 'updated_at' => now()]);
        DB::table('settings')->where('key', 'fee_cap_naira')->delete();
        Cache::forget('settings');
    }
};
