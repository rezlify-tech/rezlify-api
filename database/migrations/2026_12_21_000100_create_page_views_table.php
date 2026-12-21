<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('page_views', function (Blueprint $table) {
            $table->id();
            $table->timestamp('viewed_at')->index();
            $table->string('host', 10);
            $table->string('path', 190);
            $table->string('section', 40);
            $table->string('visitor_id', 32);
            $table->string('user_id', 26)->nullable();
            $table->string('referrer', 80)->nullable();
            $table->string('device', 10);
            $table->string('country', 2)->nullable();
            $table->index(['host', 'viewed_at']);
            $table->index(['visitor_id', 'viewed_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('page_views');
    }
};
