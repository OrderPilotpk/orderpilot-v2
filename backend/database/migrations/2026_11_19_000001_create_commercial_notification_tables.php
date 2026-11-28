<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * B2 notification foundation (PAYG only). Two additive tables; no existing table is touched, nothing references them, and
 * nothing is read or written while COMMERCIAL_PAYG_NOTIFICATIONS_MODE is `off` (the default).
 *
 *  - commercial_notification_events: immutable facts + the immutable recipient snapshot (inside `facts`), one row per
 *    (business, kind, dedupe_key). `generation_mode` records the mode at creation and is never changed: an event recorded while
 *    only observing can never be delivered later.
 *  - commercial_notification_deliveries: delivery progress. recipient_key is NOT NULL and deterministic so the unique index
 *    behaves identically on PostgreSQL and SQLite (a nullable recipient would let duplicates through).
 *
 * Rollback drops both tables (their history is lost; export first).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('commercial_notification_events', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->string('kind', 64);
            $table->string('dedupe_key', 191);
            $table->json('facts');
            $table->string('generation_mode', 16);
            $table->timestamp('occurred_at');
            $table->timestamp('created_at');
            $table->unique(['business_id', 'kind', 'dedupe_key'], 'commercial_notification_event_unique');
            $table->index(['business_id', 'created_at'], 'commercial_notification_event_business_idx');
        });

        Schema::create('commercial_notification_deliveries', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('event_id')->constrained('commercial_notification_events')->cascadeOnDelete();
            $table->string('channel', 16);
            $table->string('recipient_key', 96);
            $table->foreignUuid('recipient_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('status', 16);
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->timestamp('next_attempt_at')->nullable();
            $table->timestamp('dispatched_at')->nullable();   // when a queued job was last dispatched (sweeper throttle; not a state)
            $table->uuid('claim_token')->nullable();
            $table->timestamp('lease_expires_at')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->string('last_error', 240)->nullable();
            $table->string('suppression_reason', 64)->nullable();
            $table->timestamps();
            $table->unique(['event_id', 'channel', 'recipient_key'], 'commercial_notification_delivery_unique');
            $table->index(['status', 'next_attempt_at'], 'commercial_notification_delivery_due_idx');
            $table->index(['status', 'lease_expires_at'], 'commercial_notification_delivery_lease_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('commercial_notification_deliveries');
        Schema::dropIfExists('commercial_notification_events');
    }
};
