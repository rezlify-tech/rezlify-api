<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('reports', function (Blueprint $table) {
            $table->id();
            $table->foreignUlid('reporter_id')->constrained('users')->cascadeOnDelete();
            // A listing, user or message. String id because listings/users use ULIDs and messages use numbers.
            $table->string('reportable_type');
            $table->string('reportable_id', 26);
            $table->string('reason', 30);                     // scam, fake_item, prohibited, wrong_category, offensive, other
            $table->text('details')->nullable();
            $table->string('status', 20)->default('open');    // open, reviewing, actioned, dismissed
            $table->foreignUlid('handled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('handled_at')->nullable();
            $table->timestamps();

            $table->index(['reportable_type', 'reportable_id']);
            $table->index('status');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('reports');
    }
};