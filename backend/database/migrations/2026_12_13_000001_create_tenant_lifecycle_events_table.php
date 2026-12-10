<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // Phase 4 (P4d): the audit trail of tenant retention and deletion decisions (anonymise, purge, refused purge, dry run).
    // It deliberately has NO foreign key to businesses: the trail of a purge must outlive the business it describes, and a
    // commercial_audit_records row would be cascade-deleted with it. It is append-only (database triggers, SQLite and PostgreSQL).
    public function up(): void
    {
        Schema::create('tenant_lifecycle_events', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('business_id');
            $table->string('business_name_hash', 64)->nullable();   // sha256 of the name at the time; the name itself is personal data
            $table->string('action', 40);                            // anonymise | purge | purge_refused | dry_run_anonymise | dry_run_purge | purge_all
            $table->string('outcome', 24);                           // completed | refused | dry_run | failed
            $table->uuid('actor_id')->nullable();
            $table->text('reason')->nullable();
            $table->json('details')->nullable();                     // counts only (retained tables, rows removed); no personal data
            $table->timestamp('created_at')->useCurrent();
            $table->index(['business_id', 'created_at']);
        });

        $driver = DB::connection()->getDriverName();
        if ($driver === 'pgsql') {
            DB::unprepared(<<<'SQL'
CREATE OR REPLACE FUNCTION op_guard_tenant_lifecycle_events() RETURNS trigger AS $fn$
BEGIN
    RAISE EXCEPTION 'TENANT_LIFECYCLE_EVENT_IMMUTABLE: tenant lifecycle events are append-only (immutable)' USING ERRCODE = 'restrict_violation';
END
$fn$ LANGUAGE plpgsql;
SQL);
            DB::unprepared('CREATE TRIGGER op_tenant_lifecycle_events_guard BEFORE UPDATE OR DELETE ON tenant_lifecycle_events FOR EACH ROW EXECUTE FUNCTION op_guard_tenant_lifecycle_events()');
        } elseif ($driver === 'sqlite') {
            $abort = "SELECT RAISE(ABORT, 'TENANT_LIFECYCLE_EVENT_IMMUTABLE: tenant lifecycle events are append-only (immutable)')";
            DB::unprepared("CREATE TRIGGER op_tenant_lifecycle_events_no_update BEFORE UPDATE ON tenant_lifecycle_events FOR EACH ROW BEGIN {$abort}; END");
            DB::unprepared("CREATE TRIGGER op_tenant_lifecycle_events_no_delete BEFORE DELETE ON tenant_lifecycle_events FOR EACH ROW BEGIN {$abort}; END");
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('tenant_lifecycle_events') && DB::table('tenant_lifecycle_events')->exists()) {
            throw new \RuntimeException('Refusing to drop tenant_lifecycle_events: it holds audit rows (append-only). Export them first.');
        }
        $driver = DB::connection()->getDriverName();
        if ($driver === 'pgsql') {
            DB::unprepared('DROP TRIGGER IF EXISTS op_tenant_lifecycle_events_guard ON tenant_lifecycle_events');
            DB::unprepared('DROP FUNCTION IF EXISTS op_guard_tenant_lifecycle_events()');
        } elseif ($driver === 'sqlite') {
            DB::unprepared('DROP TRIGGER IF EXISTS op_tenant_lifecycle_events_no_update');
            DB::unprepared('DROP TRIGGER IF EXISTS op_tenant_lifecycle_events_no_delete');
        }
        Schema::dropIfExists('tenant_lifecycle_events');
    }
};
