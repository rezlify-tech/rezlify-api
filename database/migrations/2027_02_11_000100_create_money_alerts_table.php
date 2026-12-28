<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Which stuck payouts staff have already been emailed about, so each is sent once.
        Schema::create('money_alerts', function (Blueprint $table) {
            $table->id();
            $table->string('key', 190)->unique();
            $table->timestamp('created_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('money_alerts');
    }
};
