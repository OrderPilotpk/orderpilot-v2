<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    // Model events do not run for a query-builder update, a raw statement, an upsert, a bulk update or withoutEvents(). Money rules must
    // not depend on every caller using Eloquent, so the database itself refuses: (1) any change to restaurant_orders.commercial_model
    // once the row exists, and (2) any update, delete or truncate of the append-only business_commercial_models history. Inserts stay
    // free; every other order column stays writable. PostgreSQL and SQLite (the test database) are supported.
    public function up(): void
    {
        $driver = DB::connection()->getDriverName();

        if ($driver === 'pgsql') {
            DB::unprepared(<<<'SQL'
CREATE OR REPLACE FUNCTION op_guard_order_commercial_model() RETURNS trigger AS $fn$
BEGIN
    RAISE EXCEPTION 'ORDER_COMMERCIAL_MODEL_IMMUTABLE: the commercial model of an order is fixed when it is created (immutable)' USING ERRCODE = 'restrict_violation';
END
$fn$ LANGUAGE plpgsql;
SQL);
            DB::unprepared(<<<'SQL'
CREATE TRIGGER op_orders_commercial_model_immutable BEFORE UPDATE OF commercial_model ON restaurant_orders
FOR EACH ROW WHEN (OLD.commercial_model IS DISTINCT FROM NEW.commercial_model) EXECUTE FUNCTION op_guard_order_commercial_model();
SQL);
            DB::unprepared(<<<'SQL'
CREATE OR REPLACE FUNCTION op_guard_commercial_model_history() RETURNS trigger AS $fn$
BEGIN
    RAISE EXCEPTION 'COMMERCIAL_MODEL_HISTORY_IMMUTABLE: commercial model history is append-only (immutable)' USING ERRCODE = 'restrict_violation';
END
$fn$ LANGUAGE plpgsql;
SQL);
            DB::unprepared('CREATE TRIGGER op_commercial_model_history_no_change BEFORE UPDATE OR DELETE ON business_commercial_models FOR EACH ROW EXECUTE FUNCTION op_guard_commercial_model_history()');
            DB::unprepared('CREATE TRIGGER op_commercial_model_history_no_truncate BEFORE TRUNCATE ON business_commercial_models FOR EACH STATEMENT EXECUTE FUNCTION op_guard_commercial_model_history()');

            return;
        }

        if ($driver === 'sqlite') {
            DB::unprepared("CREATE TRIGGER op_orders_commercial_model_immutable BEFORE UPDATE OF commercial_model ON restaurant_orders FOR EACH ROW WHEN OLD.commercial_model IS NOT NEW.commercial_model BEGIN SELECT RAISE(ABORT, 'ORDER_COMMERCIAL_MODEL_IMMUTABLE: the commercial model of an order is fixed when it is created (immutable)'); END");
            DB::unprepared("CREATE TRIGGER op_commercial_model_history_no_update BEFORE UPDATE ON business_commercial_models FOR EACH ROW BEGIN SELECT RAISE(ABORT, 'COMMERCIAL_MODEL_HISTORY_IMMUTABLE: commercial model history is append-only (immutable)'); END");
            DB::unprepared("CREATE TRIGGER op_commercial_model_history_no_delete BEFORE DELETE ON business_commercial_models FOR EACH ROW BEGIN SELECT RAISE(ABORT, 'COMMERCIAL_MODEL_HISTORY_IMMUTABLE: commercial model history is append-only (immutable)'); END");
        }
    }

    public function down(): void
    {
        $driver = DB::connection()->getDriverName();

        if ($driver === 'pgsql') {
            DB::unprepared('DROP TRIGGER IF EXISTS op_orders_commercial_model_immutable ON restaurant_orders');
            DB::unprepared('DROP TRIGGER IF EXISTS op_commercial_model_history_no_change ON business_commercial_models');
            DB::unprepared('DROP TRIGGER IF EXISTS op_commercial_model_history_no_truncate ON business_commercial_models');
            DB::unprepared('DROP FUNCTION IF EXISTS op_guard_order_commercial_model()');
            DB::unprepared('DROP FUNCTION IF EXISTS op_guard_commercial_model_history()');

            return;
        }

        if ($driver === 'sqlite') {
            DB::unprepared('DROP TRIGGER IF EXISTS op_orders_commercial_model_immutable');
            DB::unprepared('DROP TRIGGER IF EXISTS op_commercial_model_history_no_update');
            DB::unprepared('DROP TRIGGER IF EXISTS op_commercial_model_history_no_delete');
        }
    }
};
