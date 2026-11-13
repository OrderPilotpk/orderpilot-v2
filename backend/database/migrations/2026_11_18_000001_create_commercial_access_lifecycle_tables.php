<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 7: commercial access lifecycle and finance incidents (contract §11a). Additive only; nothing is backfilled.
 *
 * - business_commercial_access_states       one row per PAYG restaurant once the lifecycle has evaluated it: the current
 *                                           commercial state (healthy | grace | paused) and its latest grace episode. It is
 *                                           also the row lock that serializes transitions of one restaurant.
 * - business_commercial_access_transitions  append-only history of every state change (immutable), numbered per restaurant
 *                                           (unique business + sequence), with the trigger, the wallet facts and the policy
 *                                           in force when it happened.
 * - commercial_finance_incidents            SuperAdmin finance incidents (first kind: a negative wallet balance). At most one
 *                                           uncleared incident per restaurant and kind (partial unique index). Clearing is a
 *                                           recorded fact. A SuperAdmin may acknowledge it while the debt remains (it stays
 *                                           outstanding) and can resolve it only after clearance, with a reason. The causing and
 *                                           clearing transactions are traced from the ledger, or marked unresolved. No money moves.
 *
 * Rows are written only while COMMERCIAL_ACCESS_LIFECYCLE_MODE is observe or enforce (default off). Rollback drops the three
 * tables; no other table references them and no existing row is touched. Their history is lost on rollback, so export it first.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('business_commercial_access_states', function (Blueprint $table) {
            $table->foreignUuid('business_id')->primary()->constrained('businesses')->cascadeOnDelete();
            $table->string('state', 16);                               // healthy | grace | paused
            $table->string('reason_code', 40);
            $table->timestamp('grace_started_at')->nullable();         // the latest grace episode (kept after recovery)
            $table->timestamp('grace_ends_at')->nullable();
            $table->unsignedSmallInteger('grace_hours')->nullable();   // policy pinned when the episode started (null: none)
            $table->string('grace_mode', 16)->nullable();              // observe | enforce when the episode started
            $table->bigInteger('grace_funding_minor')->nullable();     // verified top-up money (not reversed) when it started
            $table->unsignedInteger('sequence')->default(0);           // the last transition number
            $table->timestamp('last_transition_at')->nullable();
            $table->timestamps();
        });

        Schema::create('business_commercial_access_transitions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->unsignedInteger('sequence');
            $table->string('from_state', 16);
            $table->string('to_state', 16);
            $table->string('reason_code', 40);
            $table->string('trigger', 32);
            $table->timestamp('grace_started_at')->nullable();
            $table->timestamp('grace_ends_at')->nullable();
            $table->unsignedSmallInteger('grace_hours')->nullable();
            $table->string('policy_mode', 16);
            $table->bigInteger('available_minor');
            $table->bigInteger('admission_floor_minor')->nullable();
            $table->uuid('wallet_transaction_id')->nullable();
            $table->bigInteger('grace_funding_minor')->nullable();
            $table->timestamp('occurred_at');
            $table->timestamp('created_at');

            $table->unique(['business_id', 'sequence'], 'commercial_access_transition_sequence_unique');
            $table->index(['business_id', 'occurred_at'], 'commercial_access_transition_time_idx');
        });

        Schema::create('commercial_finance_incidents', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->string('kind', 40);                                // wallet_negative_balance
            $table->bigInteger('opening_balance_minor');              // the balance right after the transaction that caused it
            $table->uuid('opening_wallet_transaction_id')->nullable(); // that transaction, traced from the ledger (null when unresolved)
            $table->string('opening_cause', 16);                       // identified | unresolved
            $table->bigInteger('detected_balance_minor');              // the balance when the incident was recorded
            $table->timestamp('opened_at');
            $table->timestamp('acknowledged_at')->nullable();          // a SuperAdmin noted it while the debt remains (still outstanding)
            $table->uuid('acknowledged_by_id')->nullable();
            $table->string('acknowledgement_note', 500)->nullable();
            $table->timestamp('cleared_at')->nullable();               // the condition is gone (balance back to zero or above)
            $table->bigInteger('clearing_balance_minor')->nullable();
            $table->uuid('clearing_wallet_transaction_id')->nullable();
            $table->string('clearing_cause', 16)->nullable();          // identified | unresolved
            $table->timestamp('resolved_at')->nullable();              // a SuperAdmin closed it AFTER clearance, with a reason
            $table->uuid('resolved_by_id')->nullable();
            $table->string('resolution_reason', 500)->nullable();
            $table->timestamps();

            $table->index(['kind', 'resolved_at', 'opened_at'], 'commercial_finance_incident_queue_idx');
            $table->index(['business_id', 'opened_at'], 'commercial_finance_incident_business_idx');
        });

        // At most one uncleared incident of a kind per restaurant, even under concurrent writers (PostgreSQL and SQLite).
        DB::statement(
            'CREATE UNIQUE INDEX commercial_finance_incident_open_unique ON commercial_finance_incidents (business_id, kind) WHERE cleared_at IS NULL'
        );
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS commercial_finance_incident_open_unique');
        Schema::dropIfExists('commercial_finance_incidents');
        Schema::dropIfExists('business_commercial_access_transitions');
        Schema::dropIfExists('business_commercial_access_states');
    }
};
