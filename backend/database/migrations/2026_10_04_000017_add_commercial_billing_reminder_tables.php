<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('commercial_billing_platform_settings', function (Blueprint $table): void {
            $table->boolean('reminders_enabled')->default(true);
        });

        Schema::create('commercial_billing_reminder_events', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->foreignUuid('business_billing_statement_id')->constrained('business_billing_statements')->cascadeOnDelete();
            $table->string('event_type', 32);
            $table->string('title');
            $table->text('message');
            $table->string('currency', 3);
            $table->unsignedBigInteger('amount_due_minor');
            $table->timestamp('due_at')->nullable();
            $table->unsignedBigInteger('pending_payment_minor')->default(0);
            $table->string('payment_coverage_state', 32)->default('none');
            $table->timestamp('created_at')->useCurrent();

            $table->unique(['business_billing_statement_id', 'event_type'], 'cb_reminder_events_stmt_event_unique');
            $table->index(['business_id', 'created_at'], 'cb_reminder_events_biz_created_index');
            $table->index(['business_billing_statement_id', 'created_at'], 'cb_reminder_events_stmt_created_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('commercial_billing_reminder_events');

        Schema::table('commercial_billing_platform_settings', function (Blueprint $table): void {
            $table->dropColumn('reminders_enabled');
        });
    }
};
