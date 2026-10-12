<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('business_ai_spend_reservations', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->uuid('ai_run_id')->nullable();
            $table->foreignUuid('conversation_id')->nullable()->constrained('conversations')->nullOnDelete();
            $table->string('provider');
            $table->string('provider_mode');
            $table->string('billing_type');
            if (Schema::getConnection()->getDriverName() === 'sqlite') {
                $table->string('reserved_amount_pkr', 30);
                $table->string('actual_billable_amount_pkr', 30)->nullable();
            } else {
                $table->decimal('reserved_amount_pkr', 24, 12);
                $table->decimal('actual_billable_amount_pkr', 24, 12)->nullable();
            }
            $table->string('status')->default('active');
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('settled_at')->nullable();
            $table->timestamp('released_at')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->index(['business_id', 'status']);
            $table->index('ai_run_id');
            $table->index('expires_at');
        });

        Schema::create('business_ai_billing_events', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->string('event_type');
            $table->decimal('threshold_percent', 7, 3)->nullable();
            $table->string('billing_type');
            $table->string('idempotency_key')->unique();
            $table->timestamp('period_start')->nullable();
            $table->timestamp('period_end')->nullable();
            $table->json('snapshot');
            $table->timestamps();

            $table->index(['business_id', 'event_type']);
        });

        Schema::table('ai_provider_calls', function (Blueprint $table) {
            $table->foreignUuid('spend_reservation_id')->nullable()->after('business_id')
                ->constrained('business_ai_spend_reservations')->nullOnDelete();
            $table->unique('spend_reservation_id');
        });
    }

    public function down(): void
    {
        Schema::table('ai_provider_calls', function (Blueprint $table) {
            $table->dropForeign(['spend_reservation_id']);
            $table->dropUnique(['spend_reservation_id']);
            $table->dropColumn('spend_reservation_id');
        });

        Schema::dropIfExists('business_ai_billing_events');
        Schema::dropIfExists('business_ai_spend_reservations');
    }
};
