<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Phase 3 review (P0): a commission-refund idempotency key is unique per restaurant, so two refunds of DIFFERENT orders can
 * never both succeed with the same key, even if application-level serialization were ever bypassed.
 *
 * A PARTIAL unique index: it covers only refund audit rows (action 'wallet_commission_refunded'), so no other or historical
 * audit record is constrained or rewritten. Refund rows exist only from Phase 3, so nothing can already conflict. Plain SQL
 * that both PostgreSQL and SQLite support. Rollback drops the index only.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(
            'CREATE UNIQUE INDEX commercial_audit_refund_idempotency_unique ON commercial_audit_records (business_id, idempotency_key) '
            ."WHERE action = 'wallet_commission_refunded' AND idempotency_key IS NOT NULL"
        );
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS commercial_audit_refund_idempotency_unique');
    }
};
