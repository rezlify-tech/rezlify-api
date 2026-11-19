<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * One business can sell items, offer services (as an artisan), or both. Services get their own
 * review: an approved shop that adds services (say, a shoe seller who also mends shoes) only shows
 * among artisans once staff check them.
 *   services_status: null (no services) | pending | active | rejected
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('shops', function (Blueprint $table) {
            $table->string('services_status', 20)->nullable()->after('years_experience');
            $table->text('services_reason')->nullable()->after('services_status');
            $table->timestamp('services_submitted_at')->nullable()->after('services_reason');
            $table->timestamp('services_approved_at')->nullable()->after('services_submitted_at');
            $table->index(['services_status', 'trade']);
        });

        // Artisans who applied before this: their services follow their business's review.
        DB::table('shops')->whereNotNull('trade')->where('status', 'active')
            ->update(['services_status' => 'active', 'services_approved_at' => DB::raw('approved_at')]);
        DB::table('shops')->whereNotNull('trade')->where('status', '!=', 'active')
            ->update(['services_status' => 'pending']);
    }

    public function down(): void
    {
        Schema::table('shops', function (Blueprint $table) {
            $table->dropIndex(['services_status', 'trade']);
            $table->dropColumn(['services_status', 'services_reason', 'services_submitted_at', 'services_approved_at']);
        });
    }
};
