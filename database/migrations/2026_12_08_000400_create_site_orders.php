<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Orders placed on a business website. The price, name and amount of every line are copied here when the
 * order is made, so later changes to the product never change what the customer agreed to.
 *
 * Payment is a separate step that comes later; until then an order is a request the business confirms
 * and settles directly with the customer (payment_status stays "unpaid").
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('site_orders', function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('site_id')->constrained()->cascadeOnDelete();
            // What the customer is told ("A7K2Q9"): short, easy to read out on a call.
            $table->string('code', 8);
            $table->string('customer_name', 80);
            $table->string('phone', 20);
            $table->string('email', 160)->nullable();
            // pickup | delivery
            $table->string('delivery_method', 10);
            $table->string('address', 300)->nullable();
            $table->string('note', 500)->nullable();
            $table->unsignedBigInteger('subtotal');
            // new → confirmed → completed, or cancelled
            $table->string('status', 12)->default('new')->index();
            $table->string('payment_status', 12)->default('unpaid');
            $table->timestamp('status_changed_at')->nullable();
            // A one-way hash of the sender's IP (to spot floods), never the IP itself.
            $table->string('ip_hash', 64)->nullable()->index();
            $table->timestamps();

            $table->unique(['site_id', 'code']);
            $table->index(['site_id', 'created_at']);
        });

        Schema::create('site_order_items', function (Blueprint $table) {
            $table->id();
            $table->foreignUlid('site_order_id')->constrained('site_orders')->cascadeOnDelete();
            // Kept only to put stock back; the order stays readable if the product is deleted later.
            $table->foreignId('site_product_id')->nullable()->constrained('site_products')->nullOnDelete();
            $table->foreignId('site_product_variant_id')->nullable()->constrained('site_product_variants')->nullOnDelete();
            $table->string('name', 120);
            $table->string('variant_label', 120)->nullable();
            $table->string('unit', 20);
            $table->decimal('quantity', 10, 3);
            $table->unsignedBigInteger('unit_price');
            $table->unsignedBigInteger('line_total');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('site_order_items');
        Schema::dropIfExists('site_orders');
    }
};
