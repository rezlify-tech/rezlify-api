<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('listings', function (Blueprint $table) {
            // e.g. [{"code":"contact_info","label":"Phone number in the description"}]
            $table->jsonb('risk_flags')->nullable()->after('rejection_reason');
            $table->foreignUlid('reviewed_by')->nullable()->after('risk_flags')->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable()->after('reviewed_by');
        });

        // Every moderation decision, so you can always see who did what and why.
        Schema::create('moderation_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignUlid('moderator_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('subject_type', 40);   // listing (later: user, message)
            $table->string('subject_id', 40);
            $table->string('action', 30);         // approved, rejected, removed, restored
            $table->text('reason')->nullable();
            $table->jsonb('meta')->nullable();    // e.g. the risk flags at the time
            $table->timestamp('created_at')->useCurrent();

            $table->index(['subject_type', 'subject_id']);
            $table->index('moderator_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('moderation_logs');

        Schema::table('listings', function (Blueprint $table) {
            $table->dropConstrainedForeignId('reviewed_by');
            $table->dropColumn(['risk_flags', 'reviewed_at']);
        });
    }
};
