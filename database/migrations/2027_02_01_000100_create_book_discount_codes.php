<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Discount codes an author makes for a book they sell, and which code (and how much off) a sale used. Amounts are kobo. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('book_discount_codes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('sermon_book_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('user_id')->constrained()->cascadeOnDelete();
            $table->string('code', 20);
            $table->unsignedTinyInteger('percent');
            $table->timestamp('ends_at')->nullable();
            $table->unsignedInteger('max_uses')->nullable();
            $table->boolean('active')->default(true);
            $table->timestamps();

            $table->unique(['sermon_book_id', 'code']);
        });

        Schema::table('book_sales', function (Blueprint $table) {
            $table->unsignedBigInteger('discount_code_id')->nullable()->index();
            $table->unsignedBigInteger('discount_amount')->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('book_sales', function (Blueprint $table) {
            $table->dropIndex(['discount_code_id']);
            $table->dropColumn(['discount_code_id', 'discount_amount']);
        });
        Schema::dropIfExists('book_discount_codes');
    }
};
