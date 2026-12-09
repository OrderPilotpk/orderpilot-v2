<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Monthly billing Phase 3 (payments): a refund record needs a SECOND approver. The refunds table is append-only (guard migration);
 * this adds the insert-time rule requested_by <> approved_by in the database, on PostgreSQL and SQLite, so no caller can skip the service.
 */
return new class extends Migration
{
    public function up(): void
    {
        $driver = DB::connection()->getDriverName();
        if ($driver === 'pgsql') {
            DB::unprepared(<<<'SQL'
CREATE OR REPLACE FUNCTION op_guard_sub_refund_approver() RETURNS trigger AS $fn$
BEGIN
    IF NEW.requested_by_id = NEW.approved_by_id THEN
        RAISE EXCEPTION 'SUBSCRIPTION_REFUND_SAME_ACTOR: a refund needs a second approver' USING ERRCODE = 'check_violation';
    END IF;
    RETURN NEW;
END
$fn$ LANGUAGE plpgsql;
SQL);
            DB::unprepared('CREATE TRIGGER op_sub_refund_approver BEFORE INSERT ON subscription_refunds FOR EACH ROW EXECUTE FUNCTION op_guard_sub_refund_approver()');
        } elseif ($driver === 'sqlite') {
            DB::unprepared("CREATE TRIGGER op_sub_refund_approver BEFORE INSERT ON subscription_refunds FOR EACH ROW WHEN NEW.requested_by_id = NEW.approved_by_id
                BEGIN SELECT RAISE(ABORT, 'SUBSCRIPTION_REFUND_SAME_ACTOR: a refund needs a second approver'); END");
        }
    }

    public function down(): void
    {
        $driver = DB::connection()->getDriverName();
        if ($driver === 'pgsql') {
            DB::unprepared('DROP TRIGGER IF EXISTS op_sub_refund_approver ON subscription_refunds');
            DB::unprepared('DROP FUNCTION IF EXISTS op_guard_sub_refund_approver()');
        } elseif ($driver === 'sqlite') {
            DB::unprepared('DROP TRIGGER IF EXISTS op_sub_refund_approver');
        }
    }
};
