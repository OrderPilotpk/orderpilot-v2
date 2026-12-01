<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Meta's own message counts per business number, read from the WhatsApp Business Account's `pricing_analytics` (Graph API).
 *
 * whatsapp_meta_usage_points: one row per (number, Meta day, pricing category, pricing type) with Meta's volume and its approximate
 * cost in the Messaging account's currency (null when Meta does not report cost, e.g. an account on a partner's credit line). A sync
 * replaces the rows of the window it read, so Meta's late corrections replace earlier figures. No message content, no recipient.
 *
 * whatsapp_meta_usage_syncs: per number, the window Meta has been read for, when, and the last error, so the usage screen can say
 * whether Meta's figures cover a month.
 *
 * Additive only; no existing table changes. Rollback: `php artisan migrate:rollback --step=1` drops both tables.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('whatsapp_meta_usage_points', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->string('phone_number_id', 64);
            $table->string('waba_id', 64);
            $table->timestamp('bucket_start');
            $table->timestamp('bucket_end');
            $table->string('pricing_category', 64);
            $table->string('pricing_type', 64);
            $table->unsignedInteger('volume');
            $table->decimal('cost', 18, 6)->nullable();
            $table->string('currency', 8)->nullable();
            $table->timestamp('fetched_at');

            $table->unique(['phone_number_id', 'bucket_start', 'pricing_category', 'pricing_type'], 'wa_meta_usage_point_unique');
            $table->index(['business_id', 'bucket_start'], 'wa_meta_usage_business_time_idx');
        });

        Schema::create('whatsapp_meta_usage_syncs', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->string('phone_number_id', 64)->unique();
            $table->string('waba_id', 64);
            $table->timestamp('covered_from')->nullable();
            $table->timestamp('covered_until')->nullable();
            $table->timestamp('synced_at')->nullable();
            $table->timestamp('last_attempt_at')->nullable();
            $table->string('last_error', 500)->nullable();
            $table->string('currency', 8)->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('whatsapp_meta_usage_points');
        Schema::dropIfExists('whatsapp_meta_usage_syncs');
    }
};
