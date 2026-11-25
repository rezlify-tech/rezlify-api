<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The trade's own questions on a website's request form (the car, the type of place…) and photos. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('site_leads', function (Blueprint $table) {
            $table->string('trade', 60)->nullable()->after('service');
            // [['key', 'label', 'value'], …], as asked when the request was sent.
            $table->json('answers')->nullable()->after('details');
            // Storage paths of the customer's photos.
            $table->json('photos')->nullable()->after('answers');
        });
    }

    public function down(): void
    {
        Schema::table('site_leads', function (Blueprint $table) {
            $table->dropColumn(['trade', 'answers', 'photos']);
        });
    }
};
