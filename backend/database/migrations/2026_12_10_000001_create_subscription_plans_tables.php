<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Monthly billing Phase 2: dynamic subscription plans and immutable plan versions, plus the public catalog revision counter.
 * Nothing here is referenced by any restaurant yet (subscriptions arrive in Phase 3). The legacy `plans` table is untouched.
 *
 * Immutability is enforced by the database as well as by the models: a published version can only move to `superseded`, a published
 * or superseded version can never be deleted or truncated, and a plan that was ever published keeps its slug and cannot be deleted.
 * PostgreSQL and SQLite (the test database) are supported.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('subscription_plans', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('slug', 80)->unique();
            $table->string('internal_name', 120);
            $table->string('status', 16)->default('draft');            // draft | published | archived
            $table->string('visibility', 16)->default('private');      // public | private
            $table->unsignedInteger('display_order')->default(0);
            $table->boolean('is_recommended')->default(false);
            $table->uuid('current_version_id')->nullable();
            $table->boolean('ever_published')->default(false);
            $table->timestamp('archived_at')->nullable();
            $table->uuid('created_by')->nullable();
            $table->timestamps();
            $table->index(['status', 'visibility', 'display_order']);
        });

        Schema::create('subscription_plan_versions', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('plan_id');
            $table->unsignedInteger('version');
            $table->string('name', 120)->nullable();
            $table->text('description')->nullable();
            $table->unsignedBigInteger('price_minor')->nullable();
            $table->string('currency', 3)->default('PKR');
            $table->string('interval', 16)->default('month');
            $table->jsonb('features');
            $table->jsonb('limits');
            $table->string('status', 16)->default('draft');            // draft | published | superseded
            $table->timestamp('published_at')->nullable();
            $table->uuid('published_by')->nullable();
            $table->text('change_reason')->nullable();
            $table->uuid('created_by')->nullable();
            $table->timestamps();
            $table->foreign('plan_id')->references('id')->on('subscription_plans')->cascadeOnDelete();
            $table->unique(['plan_id', 'version']);
        });

        // One open draft and one published version per plan, and at most one recommended plan.
        DB::statement("CREATE UNIQUE INDEX subscription_plan_versions_one_draft ON subscription_plan_versions (plan_id) WHERE status = 'draft'");
        DB::statement("CREATE UNIQUE INDEX subscription_plan_versions_one_published ON subscription_plan_versions (plan_id) WHERE status = 'published'");
        DB::statement('CREATE UNIQUE INDEX subscription_plans_one_recommended ON subscription_plans (is_recommended) WHERE is_recommended = true');

        Schema::create('subscription_catalog_revisions', function (Blueprint $table): void {
            $table->unsignedSmallInteger('id')->primary();
            $table->unsignedBigInteger('revision')->default(1);
            $table->timestamp('updated_at')->nullable();
        });
        DB::table('subscription_catalog_revisions')->insert(['id' => 1, 'revision' => 1, 'updated_at' => now()]);

        $this->createGuards();
    }

    public function down(): void
    {
        $published = Schema::hasTable('subscription_plan_versions')
            && DB::table('subscription_plan_versions')->whereIn('status', ['published', 'superseded'])->exists();
        if ($published) {
            throw new RuntimeException('Refusing to roll back: published plan versions exist and are immutable records.');
        }
        $this->dropGuards();
        Schema::dropIfExists('subscription_catalog_revisions');
        Schema::dropIfExists('subscription_plan_versions');
        Schema::dropIfExists('subscription_plans');
    }

    private function createGuards(): void
    {
        $driver = DB::connection()->getDriverName();

        if ($driver === 'pgsql') {
            DB::unprepared(<<<'SQL'
CREATE OR REPLACE FUNCTION op_guard_plan_version() RETURNS trigger AS $fn$
BEGIN
    IF TG_OP = 'DELETE' THEN
        IF OLD.status <> 'draft' THEN
            RAISE EXCEPTION 'PLAN_VERSION_IMMUTABLE: a published plan version can never be deleted (immutable)' USING ERRCODE = 'restrict_violation';
        END IF;
        RETURN OLD;
    END IF;
    IF OLD.status = 'superseded' THEN
        RAISE EXCEPTION 'PLAN_VERSION_IMMUTABLE: a superseded plan version cannot change (immutable)' USING ERRCODE = 'restrict_violation';
    END IF;
    IF OLD.status = 'published' THEN
        IF NEW.status <> 'superseded'
           OR NEW.plan_id IS DISTINCT FROM OLD.plan_id OR NEW.version IS DISTINCT FROM OLD.version OR NEW.name IS DISTINCT FROM OLD.name
           OR NEW.description IS DISTINCT FROM OLD.description OR NEW.price_minor IS DISTINCT FROM OLD.price_minor
           OR NEW.currency IS DISTINCT FROM OLD.currency OR NEW."interval" IS DISTINCT FROM OLD."interval"
           OR NEW.features IS DISTINCT FROM OLD.features OR NEW.limits IS DISTINCT FROM OLD.limits
           OR NEW.published_at IS DISTINCT FROM OLD.published_at OR NEW.published_by IS DISTINCT FROM OLD.published_by
           OR NEW.change_reason IS DISTINCT FROM OLD.change_reason THEN
            RAISE EXCEPTION 'PLAN_VERSION_IMMUTABLE: a published plan version can only become superseded (immutable)' USING ERRCODE = 'restrict_violation';
        END IF;
    END IF;
    RETURN NEW;
END
$fn$ LANGUAGE plpgsql;
SQL);
            DB::unprepared('CREATE TRIGGER op_plan_version_guard BEFORE UPDATE OR DELETE ON subscription_plan_versions FOR EACH ROW EXECUTE FUNCTION op_guard_plan_version()');
            DB::unprepared(<<<'SQL'
CREATE OR REPLACE FUNCTION op_guard_plan_version_truncate() RETURNS trigger AS $fn$
BEGIN
    RAISE EXCEPTION 'PLAN_VERSION_IMMUTABLE: plan versions cannot be truncated (immutable)' USING ERRCODE = 'restrict_violation';
END
$fn$ LANGUAGE plpgsql;
SQL);
            DB::unprepared('CREATE TRIGGER op_plan_version_no_truncate BEFORE TRUNCATE ON subscription_plan_versions FOR EACH STATEMENT EXECUTE FUNCTION op_guard_plan_version_truncate()');
            DB::unprepared('CREATE TRIGGER op_plan_no_truncate BEFORE TRUNCATE ON subscription_plans FOR EACH STATEMENT EXECUTE FUNCTION op_guard_plan_version_truncate()');
            DB::unprepared(<<<'SQL'
CREATE OR REPLACE FUNCTION op_guard_plan() RETURNS trigger AS $fn$
BEGIN
    IF TG_OP = 'DELETE' THEN
        IF OLD.ever_published THEN
            RAISE EXCEPTION 'PLAN_IMMUTABLE: a plan that was published can never be deleted (immutable)' USING ERRCODE = 'restrict_violation';
        END IF;
        RETURN OLD;
    END IF;
    IF OLD.ever_published AND (NEW.slug IS DISTINCT FROM OLD.slug OR NEW.ever_published = false) THEN
        RAISE EXCEPTION 'PLAN_IMMUTABLE: the slug of a published plan cannot change (immutable)' USING ERRCODE = 'restrict_violation';
    END IF;
    RETURN NEW;
END
$fn$ LANGUAGE plpgsql;
SQL);
            DB::unprepared('CREATE TRIGGER op_plan_guard BEFORE UPDATE OR DELETE ON subscription_plans FOR EACH ROW EXECUTE FUNCTION op_guard_plan()');

            return;
        }

        if ($driver === 'sqlite') {
            DB::unprepared("CREATE TRIGGER op_plan_version_no_delete BEFORE DELETE ON subscription_plan_versions FOR EACH ROW WHEN OLD.status <> 'draft' BEGIN SELECT RAISE(ABORT, 'PLAN_VERSION_IMMUTABLE: a published plan version can never be deleted (immutable)'); END");
            DB::unprepared("CREATE TRIGGER op_plan_version_superseded_frozen BEFORE UPDATE ON subscription_plan_versions FOR EACH ROW WHEN OLD.status = 'superseded' BEGIN SELECT RAISE(ABORT, 'PLAN_VERSION_IMMUTABLE: a superseded plan version cannot change (immutable)'); END");
            DB::unprepared(<<<'SQL'
CREATE TRIGGER op_plan_version_published_frozen BEFORE UPDATE ON subscription_plan_versions FOR EACH ROW WHEN OLD.status = 'published' AND (
    NEW.status <> 'superseded' OR NEW.plan_id IS NOT OLD.plan_id OR NEW.version IS NOT OLD.version OR NEW.name IS NOT OLD.name
    OR NEW.description IS NOT OLD.description OR NEW.price_minor IS NOT OLD.price_minor OR NEW.currency IS NOT OLD.currency
    OR NEW."interval" IS NOT OLD."interval" OR NEW.features IS NOT OLD.features OR NEW.limits IS NOT OLD.limits
    OR NEW.published_at IS NOT OLD.published_at OR NEW.published_by IS NOT OLD.published_by OR NEW.change_reason IS NOT OLD.change_reason)
BEGIN SELECT RAISE(ABORT, 'PLAN_VERSION_IMMUTABLE: a published plan version can only become superseded (immutable)'); END
SQL);
            DB::unprepared("CREATE TRIGGER op_plan_no_delete BEFORE DELETE ON subscription_plans FOR EACH ROW WHEN OLD.ever_published = 1 BEGIN SELECT RAISE(ABORT, 'PLAN_IMMUTABLE: a plan that was published can never be deleted (immutable)'); END");
            DB::unprepared("CREATE TRIGGER op_plan_slug_frozen BEFORE UPDATE ON subscription_plans FOR EACH ROW WHEN OLD.ever_published = 1 AND (NEW.slug IS NOT OLD.slug OR NEW.ever_published = 0) BEGIN SELECT RAISE(ABORT, 'PLAN_IMMUTABLE: the slug of a published plan cannot change (immutable)'); END");
        }
    }

    private function dropGuards(): void
    {
        $driver = DB::connection()->getDriverName();

        if ($driver === 'pgsql') {
            DB::unprepared('DROP TRIGGER IF EXISTS op_plan_version_guard ON subscription_plan_versions');
            DB::unprepared('DROP TRIGGER IF EXISTS op_plan_version_no_truncate ON subscription_plan_versions');
            DB::unprepared('DROP TRIGGER IF EXISTS op_plan_no_truncate ON subscription_plans');
            DB::unprepared('DROP TRIGGER IF EXISTS op_plan_guard ON subscription_plans');
            DB::unprepared('DROP FUNCTION IF EXISTS op_guard_plan_version()');
            DB::unprepared('DROP FUNCTION IF EXISTS op_guard_plan_version_truncate()');
            DB::unprepared('DROP FUNCTION IF EXISTS op_guard_plan()');

            return;
        }

        if ($driver === 'sqlite') {
            foreach (['op_plan_version_no_delete', 'op_plan_version_superseded_frozen', 'op_plan_version_published_frozen', 'op_plan_no_delete', 'op_plan_slug_frozen'] as $trigger) {
                DB::unprepared("DROP TRIGGER IF EXISTS {$trigger}");
            }
        }
    }
};
