<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('event_line', function (Blueprint $table) {
            $table->unsignedSmallInteger('id')->primary();
            $table->unsignedBigInteger('next_at')->default(0);
        });
        DB::table('event_line')->insert(['id' => 1, 'next_at' => 0]);
    }

    public function down(): void
    {
        Schema::dropIfExists('event_line');
    }
};
