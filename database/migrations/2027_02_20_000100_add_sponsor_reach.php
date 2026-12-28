<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Where a sponsored ad shows, what it had seen when it started, and which reminders went out. */
return new class extends Migration
{
    public function up(): void
    {
        foreach ([
            'sponsor_reach' => fn (Blueprint $t) => $t->string('sponsor_reach', 8)->nullable(),
            'sponsor_views_from' => fn (Blueprint $t) => $t->unsignedBigInteger('sponsor_views_from')->nullable(),
            'sponsor_nudged_at' => fn (Blueprint $t) => $t->timestamp('sponsor_nudged_at')->nullable(),
            'sponsor_end_mailed_at' => fn (Blueprint $t) => $t->timestamp('sponsor_end_mailed_at')->nullable(),
        ] as $column => $add) {
            if (! Schema::hasColumn('listings', $column)) {
                Schema::table('listings', fn (Blueprint $t) => $add($t));
            }
        }
        if (! Schema::hasColumn('sponsor_payments', 'reach')) {
            Schema::table('sponsor_payments', fn (Blueprint $t) => $t->string('reach', 8)->default('nation'));
        }
    }

    public function down(): void
    {
        Schema::table('listings', fn (Blueprint $t) => $t->dropColumn(['sponsor_reach', 'sponsor_views_from', 'sponsor_nudged_at', 'sponsor_end_mailed_at']));
        Schema::table('sponsor_payments', fn (Blueprint $t) => $t->dropColumn('reach'));
    }
};
