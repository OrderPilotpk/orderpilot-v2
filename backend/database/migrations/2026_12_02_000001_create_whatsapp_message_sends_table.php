<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One line per message OrderPilot sent through Meta's Cloud API, written the moment Meta accepts it, so the usage screen can count
 * a message straight away instead of waiting for Meta's delivery report or its (hours-late) analytics.
 *
 * It keeps only what counting needs: the business, the business phone number, Meta's message id, whether it was a template or a plain
 * (service) message, and when it was sent. No message text, no customer name or number. Rows older than the billing retention period
 * are pruned with the billing facts.
 *
 * Additive only; no existing table changes. Rollback: `php artisan migrate:rollback --step=1` drops it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('whatsapp_message_sends', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->string('phone_number_id', 64);
            $table->string('provider_message_id', 255);
            $table->string('kind', 16);
            $table->timestamp('sent_at');

            $table->unique(['phone_number_id', 'provider_message_id'], 'wa_message_sends_unique');
            $table->index(['business_id', 'phone_number_id', 'sent_at'], 'wa_message_sends_business_number_time_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('whatsapp_message_sends');
    }
};
