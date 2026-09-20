<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        // 1. Carts Table
        Schema::create('carts', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->foreignUuid('conversation_id')->constrained('conversations')->cascadeOnDelete();
            $table->foreignUuid('customer_id')->constrained('customers')->cascadeOnDelete();
            $table->string('cart_type', 24)->default('restaurant'); // restaurant, ecommerce
            $table->string('status', 24)->default('active'); // active, converted, abandoned
            $table->decimal('subtotal', 10, 2)->default(0.00);
            $table->decimal('delivery_fee', 10, 2)->default(0.00);
            $table->decimal('discount', 10, 2)->default(0.00);
            $table->decimal('total', 10, 2)->default(0.00);
            $table->unsignedInteger('version')->default(1);
            $table->timestamp('expires_at')->nullable();
            $table->timestamps();

            $table->index(['business_id', 'conversation_id', 'status']);
        });

        // 2. Cart Items Table
        Schema::create('cart_items', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('cart_id')->constrained('carts')->cascadeOnDelete();
            $table->foreignUuid('menu_item_id')->constrained('menu_items')->cascadeOnDelete();
            $table->string('item_name_snapshot', 180);
            $table->decimal('unit_price', 10, 2);
            $table->unsignedInteger('quantity')->default(1);
            $table->foreignUuid('variant_id')->nullable()->constrained('menu_item_variants')->nullOnDelete();
            $table->string('variant_name_snapshot', 120)->nullable();
            $table->decimal('variant_price_adjustment', 10, 2)->default(0.00);
            $table->json('add_ons_snapshot')->nullable();
            $table->text('special_instructions')->nullable();
            $table->decimal('line_total', 10, 2);
            $table->timestamps();
        });

        // 3. Restaurant Orders Table
        Schema::create('restaurant_orders', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->string('order_number', 64);
            $table->foreignUuid('customer_id')->constrained('customers')->cascadeOnDelete();
            $table->foreignUuid('conversation_id')->nullable()->constrained('conversations')->nullOnDelete();
            $table->string('status', 24)->default('pending'); // pending, confirmed, preparing, ready, out_for_delivery, delivered, cancelled
            $table->string('fulfillment_type', 24)->nullable()->default('delivery'); // delivery, pickup, dine_in
            $table->text('delivery_address')->nullable();
            $table->string('area', 120)->nullable();
            $table->decimal('subtotal', 10, 2);
            $table->decimal('delivery_fee', 10, 2)->default(0.00);
            $table->decimal('discount', 10, 2)->default(0.00);
            $table->decimal('total', 10, 2);
            $table->string('payment_method', 32)->default('cod'); // cod, card, online
            $table->string('payment_status', 24)->default('pending'); // pending, paid, refunded
            $table->string('source', 24)->default('whatsapp_ai'); // whatsapp_ai, whatsapp_human, dashboard
            $table->string('idempotency_key', 128)->nullable()->index();
            $table->text('notes')->nullable();
            $table->timestamp('placed_at');
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();

            $table->unique(['business_id', 'order_number']);
            $table->index(['business_id', 'status', 'created_at']);
        });

        // 4. Restaurant Order Items Table
        Schema::create('restaurant_order_items', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('restaurant_order_id')->constrained('restaurant_orders')->cascadeOnDelete();
            $table->foreignUuid('menu_item_id')->nullable()->constrained('menu_items')->nullOnDelete();
            $table->string('item_name_snapshot', 180);
            $table->decimal('unit_price', 10, 2);
            $table->unsignedInteger('quantity');
            $table->string('variant_name_snapshot', 120)->nullable();
            $table->decimal('variant_price_adjustment', 10, 2)->default(0.00);
            $table->json('add_ons_snapshot')->nullable();
            $table->text('special_instructions')->nullable();
            $table->decimal('line_total', 10, 2);
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('restaurant_order_items');
        Schema::dropIfExists('restaurant_orders');
        Schema::dropIfExists('cart_items');
        Schema::dropIfExists('carts');
    }
};
