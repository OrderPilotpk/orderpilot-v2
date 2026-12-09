<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The record of every billing-model change request (spec §5.3, §16): an immediate switch is written once as `executed`, a
        // scheduled monthly -> PAYG change lives here until it runs, is cancelled or is superseded. The append-only history
        // (business_commercial_models) is NOT touched by a scheduled row; it only gets a row when a transition really executes.
        Schema::create('business_commercial_model_transitions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('business_id');
            $table->string('from_model', 24);
            $table->string('to_model', 24);
            $table->string('kind', 12);                          // immediate | scheduled
            $table->string('status', 16);                        // scheduled | executed | cancelled | superseded | blocked | failed
            $table->timestamp('effective_at')->nullable();       // scheduled: end of the latest paid period; immediate: the real execution time
            $table->string('pricing_choice', 24)->nullable();    // monthly -> PAYG: payg_terms | keep_current
            $table->uuid('plan_version_id')->nullable();         // PAYG -> monthly: the published plan version
            $table->uuid('subscription_id')->nullable();         // monthly -> PAYG: the subscription this transition closes
            $table->text('reason');
            $table->string('scheduled_by_id', 64)->nullable();
            $table->string('idempotency_key', 191)->nullable();
            $table->string('request_hash', 64)->nullable();      // the same key with other input is refused
            $table->unsignedInteger('lock_version')->default(0);
            $table->json('readiness_snapshot')->nullable();     // what readiness said when it was scheduled / executed
            $table->json('blocked_reasons')->nullable();
            $table->timestamp('blocked_at')->nullable();
            $table->unsignedSmallInteger('block_attempts')->default(0);
            $table->text('recovery_notes')->nullable();
            $table->timestamp('executed_at')->nullable();
            $table->string('executed_by_id', 64)->nullable();
            $table->uuid('executed_history_id')->nullable();
            $table->json('result')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->string('cancelled_by_id', 64)->nullable();
            $table->text('cancel_reason')->nullable();
            $table->timestamp('superseded_at')->nullable();
            $table->string('supersede_reason', 64)->nullable();
            $table->uuid('previous_transition_id')->nullable();  // a reschedule keeps the old row and points back to it
            $table->uuid('replaced_by_id')->nullable();
            $table->timestamps();

            $table->index(['business_id', 'status']);
            $table->index(['status', 'effective_at']);
            $table->unique(['business_id', 'idempotency_key']);
        });
        // One live (scheduled, blocked or failed) transition per restaurant; terminal rows are unlimited history.
        DB::statement("CREATE UNIQUE INDEX transitions_one_pending_per_business ON business_commercial_model_transitions (business_id) WHERE status IN ('scheduled', 'blocked', 'failed')");

        Schema::table('business_commercial_models', function (Blueprint $table) {
            $table->string('previous_model', 24)->nullable();
            $table->json('readiness_snapshot')->nullable();
            $table->uuid('source_transition_id')->nullable();
            $table->boolean('grace_granted')->nullable();        // A-2: whether the subscription this row started may ever use grace
        });
    }

    public function down(): void
    {
        // Rolling this back would erase the record of why and when a restaurant changed billing model. Refuse while any transition exists.
        if (Schema::hasTable('business_commercial_model_transitions') && DB::table('business_commercial_model_transitions')->exists()) {
            throw new \RuntimeException('Refusing to roll back: billing-model transition records exist (business_commercial_model_transitions). They are audit evidence and are never dropped.');
        }
        if (Schema::hasColumn('business_commercial_models', 'source_transition_id')
            && DB::table('business_commercial_models')->where(fn ($q) => $q->whereNotNull('source_transition_id')->orWhereNotNull('previous_model')->orWhereNotNull('readiness_snapshot')->orWhereNotNull('grace_granted'))->exists()) {
            throw new \RuntimeException('Refusing to roll back: commercial model history rows carry transition details (previous_model, readiness_snapshot, grace_granted). The history is append-only.');
        }
        DB::statement('DROP INDEX IF EXISTS transitions_one_pending_per_business');
        Schema::dropIfExists('business_commercial_model_transitions');
        if (Schema::hasColumn('business_commercial_models', 'source_transition_id')) {
            Schema::table('business_commercial_models', function (Blueprint $table) {
                $table->dropColumn(['previous_model', 'readiness_snapshot', 'source_transition_id', 'grace_granted']);
            });
        }
    }
};
