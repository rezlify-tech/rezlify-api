<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Client galleries: a client taps a heart on the pictures they love and the photographer sees the picks.
 * A picture is a favourite from the moment it is hearted (null when it is not). The photographer can switch hearts off per project.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('site_gallery_photos', function (Blueprint $table) {
            $table->timestamp('favourited_at')->nullable()->after('position');
        });

        Schema::table('site_galleries', function (Blueprint $table) {
            $table->boolean('allow_favourites')->default(true)->after('is_active');
        });
    }

    public function down(): void
    {
        Schema::table('site_gallery_photos', fn (Blueprint $table) => $table->dropColumn('favourited_at'));
        Schema::table('site_galleries', fn (Blueprint $table) => $table->dropColumn('allow_favourites'));
    }
};
