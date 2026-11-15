<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Makes sure listings has the "specs" jsonb column (it used to be called "attributes",
 * which clashed with Eloquent). Safe to run whatever state the table is in.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('listings', 'specs')) {
            // Already correct.
        } elseif (Schema::hasColumn('listings', 'attributes')) {
            Schema::table('listings', function (Blueprint $table) {
                $table->renameColumn('attributes', 'specs');
            });
        } else {
            Schema::table('listings', function (Blueprint $table) {
                $table->jsonb('specs')->nullable()->after('quantity');
            });
        }

        if (DB::getDriverName() === 'pgsql') {
            DB::statement('DROP INDEX IF EXISTS listings_attributes_index');
            DB::statement('CREATE INDEX IF NOT EXISTS listings_specs_index ON listings USING GIN (specs jsonb_path_ops)');
        }
    }

    public function down(): void
    {
        // Nothing to undo: "specs" is the correct column name.
    }
};
