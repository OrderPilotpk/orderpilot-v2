<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Backend-owned transaction state for the agent kernel.
 *
 * "active_key" is 'active' while a row is live and NULL once finished; a unique
 * index over it allows exactly one live row per scope on PostgreSQL and SQLite
 * (NULLs never collide) without driver-specific partial indexes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('agent_transactions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->foreignUuid('conversation_id')->constrained('conversations')->cascadeOnDelete();
            $table->string('type', 40);
            $table->string('state', 30);
            $table->unsignedInteger('version')->default(1);
            $table->foreignUuid('cart_id')->nullable()->constrained('carts')->nullOnDelete();
            $table->string('fulfillment_type', 20)->nullable();
            $table->text('delivery_address')->nullable();
            $table->string('payment_method', 40)->nullable();
            $table->foreignUuid('committed_order_id')->nullable()->constrained('restaurant_orders')->nullOnDelete();
            $table->string('active_key', 10)->nullable();
            $table->timestamps();

            $table->unique(['conversation_id', 'type', 'active_key'], 'agent_transactions_one_active');
            $table->index(['business_id', 'state']);
        });

        Schema::create('agent_confirmation_requests', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->foreignUuid('conversation_id')->constrained('conversations')->cascadeOnDelete();
            $table->foreignUuid('transaction_id')->constrained('agent_transactions')->cascadeOnDelete();
            $table->unsignedInteger('transaction_version');
            $table->string('fingerprint', 64);
            $table->json('summary');
            $table->text('summary_text');
            $table->uuid('requested_by_message_id')->nullable();
            $table->uuid('issued_message_id')->nullable();
            $table->timestamp('issued_at')->nullable();
            // Inbound messages that already existed when the summary was issued; none of them can be consent.
            $table->json('preexisting_inbound_ids')->nullable();
            $table->timestamp('expires_at');
            $table->string('status', 20);
            $table->uuid('consumed_by_message_id')->nullable()->unique();
            $table->string('decision', 20)->nullable();
            $table->string('decision_reason', 500)->nullable();
            $table->foreignUuid('order_id')->nullable()->constrained('restaurant_orders')->nullOnDelete();
            $table->string('active_key', 10)->nullable();
            $table->timestamps();

            $table->unique(['transaction_id', 'active_key'], 'agent_confirmation_requests_one_active');
            $table->index(['conversation_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('agent_confirmation_requests');
        Schema::dropIfExists('agent_transactions');
    }
};
