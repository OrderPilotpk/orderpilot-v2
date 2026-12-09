<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    // Feature-override changes (and every other commercial decision) are recorded in commercial_audit_records. The model already refuses
    // updates; this makes the database refuse them too, on every write path (query builder, raw SQL, bulk update, withoutEvents()).
    // DELETE stays allowed on purpose: a tenant purge removes a restaurant's records through the foreign key cascade.
    public function up(): void
    {
        $driver = DB::connection()->getDriverName();

        if ($driver === 'pgsql') {
            DB::unprepared(<<<'SQL'
CREATE OR REPLACE FUNCTION op_guard_commercial_audit_records() RETURNS trigger AS $fn$
BEGIN
    RAISE EXCEPTION 'COMMERCIAL_AUDIT_IMMUTABLE: a commercial audit record cannot be changed (immutable)' USING ERRCODE = 'restrict_violation';
END
$fn$ LANGUAGE plpgsql;
SQL);
            DB::unprepared('CREATE TRIGGER op_commercial_audit_records_no_update BEFORE UPDATE ON commercial_audit_records FOR EACH ROW EXECUTE FUNCTION op_guard_commercial_audit_records()');

            return;
        }

        if ($driver === 'sqlite') {
            DB::unprepared("CREATE TRIGGER op_commercial_audit_records_no_update BEFORE UPDATE ON commercial_audit_records FOR EACH ROW BEGIN SELECT RAISE(ABORT, 'COMMERCIAL_AUDIT_IMMUTABLE: a commercial audit record cannot be changed (immutable)'); END");
        }
    }

    public function down(): void
    {
        $driver = DB::connection()->getDriverName();

        if ($driver === 'pgsql') {
            DB::unprepared('DROP TRIGGER IF EXISTS op_commercial_audit_records_no_update ON commercial_audit_records');
            DB::unprepared('DROP FUNCTION IF EXISTS op_guard_commercial_audit_records()');

            return;
        }

        if ($driver === 'sqlite') {
            DB::unprepared('DROP TRIGGER IF EXISTS op_commercial_audit_records_no_update');
        }
    }
};
