<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Database-level guards for the subscription tables (PostgreSQL and SQLite). Model events do not run for query-builder, raw, bulk or
 * withoutEvents() writes, and money rules must not depend on every caller using Eloquent:
 *  - invoices: amount, version, snapshot, number, dates and kind never change; status moves open->paid, open->void, paid->open only;
 *  - periods: never edited or deleted; only voided_at/voided_by_id/void_reason may be set, once; two live periods of one subscription
 *    never overlap (SQLite trigger here; PostgreSQL also has the exclusion constraint where btree_gist exists, and the same trigger);
 *  - payments: amount and invoice never change; transitions pending->verified|rejected and verified->reversed only; a verifier is never
 *    the submitter; a verified amount equals the amount; rows are never deleted;
 *  - transitions and refunds are append-only.
 */
return new class extends Migration
{
    public function up(): void
    {
        $driver = DB::connection()->getDriverName();
        if ($driver === 'pgsql') {
            $this->postgres();
        } elseif ($driver === 'sqlite') {
            $this->sqlite();
        }
    }

    public function down(): void
    {
        $driver = DB::connection()->getDriverName();
        if ($driver === 'pgsql') {
            foreach ([['op_sub_invoice_guard', 'subscription_invoices'], ['op_sub_period_guard', 'subscription_periods'], ['op_sub_period_overlap', 'subscription_periods'],
                ['op_sub_payment_guard', 'subscription_payments'], ['op_sub_transition_guard', 'subscription_status_transitions'], ['op_sub_refund_guard', 'subscription_refunds']] as [$trigger, $table]) {
                DB::unprepared("DROP TRIGGER IF EXISTS {$trigger} ON {$table}");
            }
            foreach (['op_guard_sub_invoice', 'op_guard_sub_period', 'op_guard_sub_period_overlap', 'op_guard_sub_payment', 'op_guard_sub_append_only'] as $fn) {
                DB::unprepared("DROP FUNCTION IF EXISTS {$fn}()");
            }

            return;
        }
        if ($driver === 'sqlite') {
            foreach (DB::select("select name from sqlite_master where type = 'trigger' and name like 'op_sub_%'") as $row) {
                DB::unprepared("DROP TRIGGER IF EXISTS {$row->name}");
            }
        }
    }

    private function postgres(): void
    {
        DB::unprepared(<<<'SQL'
CREATE OR REPLACE FUNCTION op_guard_sub_invoice() RETURNS trigger AS $fn$
BEGIN
    IF TG_OP = 'DELETE' THEN RAISE EXCEPTION 'SUBSCRIPTION_INVOICE_IMMUTABLE: invoices are never deleted (immutable)' USING ERRCODE = 'restrict_violation'; END IF;
    IF NEW.invoice_number IS DISTINCT FROM OLD.invoice_number OR NEW.business_id IS DISTINCT FROM OLD.business_id OR NEW.subscription_id IS DISTINCT FROM OLD.subscription_id
       OR NEW.plan_version_id IS DISTINCT FROM OLD.plan_version_id OR NEW.plan_snapshot IS DISTINCT FROM OLD.plan_snapshot OR NEW.amount_minor IS DISTINCT FROM OLD.amount_minor
       OR NEW.currency IS DISTINCT FROM OLD.currency OR NEW.kind IS DISTINCT FROM OLD.kind OR NEW.expected_period_start IS DISTINCT FROM OLD.expected_period_start
       OR NEW.issued_at IS DISTINCT FROM OLD.issued_at OR NEW.due_at IS DISTINCT FROM OLD.due_at OR NEW.terms_changed IS DISTINCT FROM OLD.terms_changed
       OR NEW.issue_key IS DISTINCT FROM OLD.issue_key OR NEW.receiving_accounts_snapshot IS DISTINCT FROM OLD.receiving_accounts_snapshot THEN
        RAISE EXCEPTION 'SUBSCRIPTION_INVOICE_IMMUTABLE: an issued invoice never changes (immutable)' USING ERRCODE = 'restrict_violation';
    END IF;
    IF NEW.status IS DISTINCT FROM OLD.status AND NOT ((OLD.status = 'open' AND NEW.status IN ('paid','void')) OR (OLD.status = 'paid' AND NEW.status = 'open')) THEN
        RAISE EXCEPTION 'SUBSCRIPTION_INVOICE_IMMUTABLE: invalid invoice status transition (immutable)' USING ERRCODE = 'restrict_violation';
    END IF;
    RETURN NEW;
END
$fn$ LANGUAGE plpgsql;
SQL);
        DB::unprepared('CREATE TRIGGER op_sub_invoice_guard BEFORE UPDATE OR DELETE ON subscription_invoices FOR EACH ROW EXECUTE FUNCTION op_guard_sub_invoice()');

        DB::unprepared(<<<'SQL'
CREATE OR REPLACE FUNCTION op_guard_sub_period() RETURNS trigger AS $fn$
BEGIN
    IF TG_OP = 'DELETE' THEN RAISE EXCEPTION 'SUBSCRIPTION_PERIOD_IMMUTABLE: coverage periods are never deleted (immutable)' USING ERRCODE = 'restrict_violation'; END IF;
    IF NEW.business_id IS DISTINCT FROM OLD.business_id OR NEW.subscription_id IS DISTINCT FROM OLD.subscription_id OR NEW.plan_version_id IS DISTINCT FROM OLD.plan_version_id
       OR NEW.starts_at IS DISTINCT FROM OLD.starts_at OR NEW.ends_at IS DISTINCT FROM OLD.ends_at OR NEW.source IS DISTINCT FROM OLD.source
       OR NEW.subscription_payment_id IS DISTINCT FROM OLD.subscription_payment_id OR NEW.reason IS DISTINCT FROM OLD.reason OR OLD.voided_at IS NOT NULL THEN
        RAISE EXCEPTION 'SUBSCRIPTION_PERIOD_IMMUTABLE: a coverage period can only be voided, once (immutable)' USING ERRCODE = 'restrict_violation';
    END IF;
    RETURN NEW;
END
$fn$ LANGUAGE plpgsql;
SQL);
        DB::unprepared('CREATE TRIGGER op_sub_period_guard BEFORE UPDATE OR DELETE ON subscription_periods FOR EACH ROW EXECUTE FUNCTION op_guard_sub_period()');

        DB::unprepared(<<<'SQL'
CREATE OR REPLACE FUNCTION op_guard_sub_period_overlap() RETURNS trigger AS $fn$
BEGIN
    IF NEW.ends_at <= NEW.starts_at THEN RAISE EXCEPTION 'SUBSCRIPTION_PERIOD_INVALID: a period must end after it starts' USING ERRCODE = 'check_violation'; END IF;
    IF NEW.voided_at IS NULL AND EXISTS (SELECT 1 FROM subscription_periods p WHERE p.subscription_id = NEW.subscription_id AND p.voided_at IS NULL AND p.id <> NEW.id
        AND p.starts_at < NEW.ends_at AND NEW.starts_at < p.ends_at) THEN
        RAISE EXCEPTION 'SUBSCRIPTION_PERIOD_OVERLAP: coverage periods of one subscription cannot overlap' USING ERRCODE = 'exclusion_violation';
    END IF;
    RETURN NEW;
END
$fn$ LANGUAGE plpgsql;
SQL);
        DB::unprepared('CREATE TRIGGER op_sub_period_overlap BEFORE INSERT ON subscription_periods FOR EACH ROW EXECUTE FUNCTION op_guard_sub_period_overlap()');

        DB::unprepared(<<<'SQL'
CREATE OR REPLACE FUNCTION op_guard_sub_payment() RETURNS trigger AS $fn$
BEGIN
    IF TG_OP = 'DELETE' THEN RAISE EXCEPTION 'SUBSCRIPTION_PAYMENT_IMMUTABLE: payments are never deleted (immutable)' USING ERRCODE = 'restrict_violation'; END IF;
    IF TG_OP = 'INSERT' THEN
        IF NEW.status <> 'pending_verification' THEN RAISE EXCEPTION 'SUBSCRIPTION_PAYMENT_INVALID_TRANSITION: a payment starts pending' USING ERRCODE = 'check_violation'; END IF;
        RETURN NEW;
    END IF;
    IF NEW.business_id IS DISTINCT FROM OLD.business_id OR NEW.subscription_invoice_id IS DISTINCT FROM OLD.subscription_invoice_id OR NEW.amount_minor IS DISTINCT FROM OLD.amount_minor
       OR NEW.external_reference IS DISTINCT FROM OLD.external_reference OR NEW.reference_key IS DISTINCT FROM OLD.reference_key OR NEW.submitted_by_id IS DISTINCT FROM OLD.submitted_by_id
       OR NEW.accepted_plan_version_id IS DISTINCT FROM OLD.accepted_plan_version_id OR NEW.accepted_amount_minor IS DISTINCT FROM OLD.accepted_amount_minor THEN
        RAISE EXCEPTION 'SUBSCRIPTION_PAYMENT_IMMUTABLE: the submitted facts of a payment never change (immutable)' USING ERRCODE = 'restrict_violation';
    END IF;
    IF NEW.status IS DISTINCT FROM OLD.status AND NOT ((OLD.status = 'pending_verification' AND NEW.status IN ('verified','rejected')) OR (OLD.status = 'verified' AND NEW.status = 'reversed')) THEN
        RAISE EXCEPTION 'SUBSCRIPTION_PAYMENT_INVALID_TRANSITION: invalid payment status transition' USING ERRCODE = 'restrict_violation';
    END IF;
    IF NEW.status = 'verified' AND (NEW.verified_by_id IS NULL OR NEW.verified_by_id = NEW.submitted_by_id OR NEW.verified_amount_minor IS DISTINCT FROM NEW.amount_minor) THEN
        RAISE EXCEPTION 'SUBSCRIPTION_PAYMENT_SEPARATION_OF_DUTIES: a different administrator must verify the exact amount' USING ERRCODE = 'check_violation';
    END IF;
    RETURN NEW;
END
$fn$ LANGUAGE plpgsql;
SQL);
        DB::unprepared('CREATE TRIGGER op_sub_payment_guard BEFORE INSERT OR UPDATE OR DELETE ON subscription_payments FOR EACH ROW EXECUTE FUNCTION op_guard_sub_payment()');

        DB::unprepared(<<<'SQL'
CREATE OR REPLACE FUNCTION op_guard_sub_append_only() RETURNS trigger AS $fn$
BEGIN
    RAISE EXCEPTION 'SUBSCRIPTION_RECORD_IMMUTABLE: this record is append-only (immutable)' USING ERRCODE = 'restrict_violation';
END
$fn$ LANGUAGE plpgsql;
SQL);
        DB::unprepared('CREATE TRIGGER op_sub_transition_guard BEFORE UPDATE OR DELETE ON subscription_status_transitions FOR EACH ROW EXECUTE FUNCTION op_guard_sub_append_only()');
        DB::unprepared('CREATE TRIGGER op_sub_refund_guard BEFORE UPDATE OR DELETE ON subscription_refunds FOR EACH ROW EXECUTE FUNCTION op_guard_sub_append_only()');
    }

    private function sqlite(): void
    {
        $abort = fn (string $code, string $text) => "SELECT RAISE(ABORT, '{$code}: {$text} (immutable)')";

        DB::unprepared('CREATE TRIGGER op_sub_invoice_no_delete BEFORE DELETE ON subscription_invoices FOR EACH ROW BEGIN '.$abort('SUBSCRIPTION_INVOICE_IMMUTABLE', 'invoices are never deleted').'; END');
        DB::unprepared('CREATE TRIGGER op_sub_invoice_guard BEFORE UPDATE ON subscription_invoices FOR EACH ROW WHEN
            NEW.invoice_number IS NOT OLD.invoice_number OR NEW.business_id IS NOT OLD.business_id OR NEW.subscription_id IS NOT OLD.subscription_id OR NEW.plan_version_id IS NOT OLD.plan_version_id
            OR NEW.plan_snapshot IS NOT OLD.plan_snapshot OR NEW.amount_minor IS NOT OLD.amount_minor OR NEW.currency IS NOT OLD.currency OR NEW.kind IS NOT OLD.kind
            OR NEW.expected_period_start IS NOT OLD.expected_period_start OR NEW.issued_at IS NOT OLD.issued_at OR NEW.due_at IS NOT OLD.due_at OR NEW.terms_changed IS NOT OLD.terms_changed
            OR NEW.issue_key IS NOT OLD.issue_key OR NEW.receiving_accounts_snapshot IS NOT OLD.receiving_accounts_snapshot
            BEGIN '.$abort('SUBSCRIPTION_INVOICE_IMMUTABLE', 'an issued invoice never changes').'; END');
        DB::unprepared("CREATE TRIGGER op_sub_invoice_status BEFORE UPDATE ON subscription_invoices FOR EACH ROW WHEN NEW.status IS NOT OLD.status
            AND NOT ((OLD.status = 'open' AND NEW.status IN ('paid','void')) OR (OLD.status = 'paid' AND NEW.status = 'open'))
            BEGIN ".$abort('SUBSCRIPTION_INVOICE_IMMUTABLE', 'invalid invoice status transition').'; END');

        DB::unprepared('CREATE TRIGGER op_sub_period_no_delete BEFORE DELETE ON subscription_periods FOR EACH ROW BEGIN '.$abort('SUBSCRIPTION_PERIOD_IMMUTABLE', 'coverage periods are never deleted').'; END');
        DB::unprepared('CREATE TRIGGER op_sub_period_guard BEFORE UPDATE ON subscription_periods FOR EACH ROW WHEN
            NEW.business_id IS NOT OLD.business_id OR NEW.subscription_id IS NOT OLD.subscription_id OR NEW.plan_version_id IS NOT OLD.plan_version_id OR NEW.starts_at IS NOT OLD.starts_at
            OR NEW.ends_at IS NOT OLD.ends_at OR NEW.source IS NOT OLD.source OR NEW.subscription_payment_id IS NOT OLD.subscription_payment_id OR NEW.reason IS NOT OLD.reason OR OLD.voided_at IS NOT NULL
            BEGIN '.$abort('SUBSCRIPTION_PERIOD_IMMUTABLE', 'a coverage period can only be voided, once').'; END');
        DB::unprepared("CREATE TRIGGER op_sub_period_overlap BEFORE INSERT ON subscription_periods FOR EACH ROW WHEN NEW.voided_at IS NULL AND EXISTS (
            SELECT 1 FROM subscription_periods p WHERE p.subscription_id = NEW.subscription_id AND p.voided_at IS NULL AND p.starts_at < NEW.ends_at AND NEW.starts_at < p.ends_at)
            BEGIN SELECT RAISE(ABORT, 'SUBSCRIPTION_PERIOD_OVERLAP: coverage periods of one subscription cannot overlap'); END");
        DB::unprepared("CREATE TRIGGER op_sub_period_valid BEFORE INSERT ON subscription_periods FOR EACH ROW WHEN NEW.ends_at <= NEW.starts_at BEGIN SELECT RAISE(ABORT, 'SUBSCRIPTION_PERIOD_INVALID: a period must end after it starts'); END");

        DB::unprepared('CREATE TRIGGER op_sub_payment_no_delete BEFORE DELETE ON subscription_payments FOR EACH ROW BEGIN '.$abort('SUBSCRIPTION_PAYMENT_IMMUTABLE', 'payments are never deleted').'; END');
        DB::unprepared("CREATE TRIGGER op_sub_payment_insert BEFORE INSERT ON subscription_payments FOR EACH ROW WHEN NEW.status <> 'pending_verification'
            BEGIN SELECT RAISE(ABORT, 'SUBSCRIPTION_PAYMENT_INVALID_TRANSITION: a payment starts pending'); END");
        DB::unprepared('CREATE TRIGGER op_sub_payment_facts BEFORE UPDATE ON subscription_payments FOR EACH ROW WHEN
            NEW.business_id IS NOT OLD.business_id OR NEW.subscription_invoice_id IS NOT OLD.subscription_invoice_id OR NEW.amount_minor IS NOT OLD.amount_minor OR NEW.external_reference IS NOT OLD.external_reference
            OR NEW.reference_key IS NOT OLD.reference_key OR NEW.submitted_by_id IS NOT OLD.submitted_by_id OR NEW.accepted_plan_version_id IS NOT OLD.accepted_plan_version_id
            OR NEW.accepted_amount_minor IS NOT OLD.accepted_amount_minor
            BEGIN '.$abort('SUBSCRIPTION_PAYMENT_IMMUTABLE', 'the submitted facts of a payment never change').'; END');
        DB::unprepared("CREATE TRIGGER op_sub_payment_status BEFORE UPDATE ON subscription_payments FOR EACH ROW WHEN NEW.status IS NOT OLD.status
            AND NOT ((OLD.status = 'pending_verification' AND NEW.status IN ('verified','rejected')) OR (OLD.status = 'verified' AND NEW.status = 'reversed'))
            BEGIN SELECT RAISE(ABORT, 'SUBSCRIPTION_PAYMENT_INVALID_TRANSITION: invalid payment status transition'); END");
        DB::unprepared("CREATE TRIGGER op_sub_payment_verified BEFORE UPDATE ON subscription_payments FOR EACH ROW WHEN NEW.status = 'verified'
            AND (NEW.verified_by_id IS NULL OR NEW.verified_by_id = NEW.submitted_by_id OR NEW.verified_amount_minor IS NOT NEW.amount_minor)
            BEGIN SELECT RAISE(ABORT, 'SUBSCRIPTION_PAYMENT_SEPARATION_OF_DUTIES: a different administrator must verify the exact amount'); END");

        foreach (['subscription_status_transitions' => 'transition', 'subscription_refunds' => 'refund'] as $table => $short) {
            DB::unprepared("CREATE TRIGGER op_sub_{$short}_no_update BEFORE UPDATE ON {$table} FOR EACH ROW BEGIN ".$abort('SUBSCRIPTION_RECORD_IMMUTABLE', 'this record is append-only').'; END');
            DB::unprepared("CREATE TRIGGER op_sub_{$short}_no_delete BEFORE DELETE ON {$table} FOR EACH ROW BEGIN ".$abort('SUBSCRIPTION_RECORD_IMMUTABLE', 'this record is append-only').'; END');
        }
    }
};
