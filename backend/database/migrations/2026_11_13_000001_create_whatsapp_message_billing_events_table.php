<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Durable, minimal billing facts from signed Meta Cloud status webhooks (plan V1.1 §21.2 D7, capture only).
 *
 * One row per (business, provider message id, status). It keeps only what is needed to reconcile Meta charges later:
 * the business phone number the status belongs to, the provider pricing/conversation classification and timestamps.
 * No message text, no customer name, no recipient number (only a keyed hash). No amounts, rates or charges: nothing
 * here is billed to anyone. Rows are not removed by the 14-day gateway-audit cleanup.
 *
 * Additive only. Rollback: `php artisan migrate:rollback --step=1` drops this table; no other table is touched.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('whatsapp_message_billing_events', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->uuid('whatsapp_connection_id')->nullable()->index();
            $table->string('phone_number_id', 64);
            $table->string('provider_message_id', 255);
            $table->string('status', 32);
            $table->timestamp('provider_status_at')->nullable();
            $table->boolean('billable')->nullable();
            $table->string('pricing_model', 32)->nullable();
            $table->string('pricing_category', 64)->nullable();
            $table->string('pricing_type', 64)->nullable();
            $table->string('conversation_id', 255)->nullable();
            $table->string('conversation_origin_type', 64)->nullable();
            $table->timestamp('conversation_expires_at')->nullable();
            $table->char('recipient_hash', 64)->nullable();
            $table->json('error_codes')->nullable();
            $table->string('capture_version', 16);
            $table->timestamp('received_at');

            $table->unique(['business_id', 'provider_message_id', 'status'], 'wa_billing_events_msg_status_unique');
            $table->index(['phone_number_id', 'provider_status_at'], 'wa_billing_events_number_time_idx');
            $table->index(['business_id', 'received_at'], 'wa_billing_events_business_time_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('whatsapp_message_billing_events');
    }
};
