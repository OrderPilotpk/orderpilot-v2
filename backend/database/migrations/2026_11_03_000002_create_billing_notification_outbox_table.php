<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('billing_notification_outbox', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('business_id');
            $table->string('billing_model', 32); // pay_per_order, monthly_subscription, all
            $table->string('event_type', 64);
            $table->uuid('event_id')->nullable();
            $table->string('entity_type', 64); // statement, invoice, payment, subscription, contract
            $table->uuid('entity_id');
            $table->string('channel', 32); // email, whatsapp, internal
            $table->string('recipient_type', 32); // owner, billing_contact
            $table->string('recipient_address', 255);
            $table->string('dedupe_key', 64)->unique();
            $table->string('title', 255);
            $table->json('payload');
            $table->string('status', 32)->default('queued'); // queued, processing, sent, failed, suppressed
            $table->string('suppression_reason', 255)->nullable();
            $table->unsignedInteger('attempts')->default(0);
            $table->unsignedInteger('max_attempts')->default(3);
            $table->timestamp('last_attempt_at')->nullable();
            $table->timestamp('next_attempt_at')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->text('last_error')->nullable();
            $table->timestamps();

            $table->index(['status', 'next_attempt_at']);
            $table->index(['business_id', 'created_at']);
            $table->index(['entity_type', 'entity_id']);
            $table->index(['billing_model', 'event_type']);
            $table->foreign('business_id')->references('id')->on('businesses')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('billing_notification_outbox');
    }
};

