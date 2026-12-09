<?php

use App\Models\Site;
use App\Support\SiteLinks;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('site_sections', function (Blueprint $table) {
            // Copies of one part on different pages share a key, so the owner fills them in once.
            $table->string('link_key', 60)->nullable()->after('settings');
        });

        // Sites made before linking: link the repeated parts, the most recently edited copy wins.
        Site::query()->each(fn (Site $site) => SiteLinks::relink($site, merge: true));
    }

    public function down(): void
    {
        Schema::table('site_sections', function (Blueprint $table) {
            $table->dropColumn('link_key');
        });
    }
};
