<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Monthly billing Phase 3: subscriptions, immutable coverage periods, immutable invoices, manual payments, payment exceptions,
 * refund records, recorded state transitions, complimentary feature grants and the invoice number counter (spec §8.1, §9.2, §9.5).
 * Everything is additive and unreferenced by any existing table. Money is an integer in minor units. Database constraints carry the
 * financial invariants (see the guards migration): the application never relies on its own checks alone.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('business_subscriptions', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('business_id');
            $table->uuid('plan_id');
            $table->uuid('plan_version_id');                                   // version used for the NEXT invoice
            $table->uuid('scheduled_plan_version_id')->nullable();
            $table->timestamp('scheduled_effective_period_start')->nullable();
            $table->timestamp('scheduled_notice_at')->nullable();
            $table->timestamp('started_at');
            $table->timestamp('trial_ends_at')->nullable();                    // copied from the business, never edited here
            $table->unsignedSmallInteger('anchor_day');                        // 1..31, local day of the billing anchor
            $table->string('timezone', 64);                                    // pinned at creation
            $table->boolean('cancel_at_period_end')->default(false);
            $table->timestamp('cancelled_at')->nullable();
            $table->string('cancel_reason', 500)->nullable();
            $table->string('current_guard', 16)->nullable();                   // 'current' while live; NULL once closed
            $table->unsignedBigInteger('lock_version')->default(0);
            $table->timestamps();
            $table->foreign('business_id')->references('id')->on('businesses')->cascadeOnDelete();
            $table->foreign('plan_id')->references('id')->on('subscription_plans')->restrictOnDelete();
            $table->foreign('plan_version_id')->references('id')->on('subscription_plan_versions')->restrictOnDelete();
            $table->foreign('scheduled_plan_version_id')->references('id')->on('subscription_plan_versions')->restrictOnDelete();
            $table->unique(['business_id', 'current_guard']);                  // at most one current subscription per restaurant
            $table->index('business_id');
        });

        Schema::create('subscription_invoice_counters', function (Blueprint $table): void {
            $table->string('period_key', 6)->primary();                        // local month, YYYYMM
            $table->unsignedBigInteger('last_number')->default(0);
        });

        Schema::create('subscription_invoices', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('invoice_number', 32)->unique();                    // e.g. OPS-202612-000001, from the locked counter
            $table->uuid('business_id');
            $table->uuid('subscription_id');
            $table->uuid('plan_version_id');
            $table->jsonb('plan_snapshot');                                    // name, version, price, features, limits as sold
            $table->unsignedBigInteger('amount_minor');
            $table->string('currency', 3)->default('PKR');
            $table->string('kind', 16);                                        // initial | renewal | reactivation
            $table->timestamp('expected_period_start');
            $table->timestamp('issued_at');
            $table->timestamp('due_at');
            $table->string('status', 8)->default('open');                      // open | paid | void
            $table->boolean('terms_changed')->default(false);
            $table->timestamp('paid_at')->nullable();
            $table->string('void_reason', 500)->nullable();
            $table->uuid('void_by')->nullable();
            $table->timestamp('voided_at')->nullable();
            $table->jsonb('receiving_accounts_snapshot')->nullable();
            $table->string('issue_key', 120)->unique();                        // idempotency: subscription:period-start:kind
            $table->timestamps();
            $table->foreign('business_id')->references('id')->on('businesses')->cascadeOnDelete();
            $table->foreign('subscription_id')->references('id')->on('business_subscriptions')->restrictOnDelete();
            $table->foreign('plan_version_id')->references('id')->on('subscription_plan_versions')->restrictOnDelete();
            $table->index(['business_id', 'status']);
        });
        DB::statement("CREATE UNIQUE INDEX subscription_invoices_one_open ON subscription_invoices (subscription_id) WHERE status = 'open'");
        DB::statement("CREATE UNIQUE INDEX subscription_invoices_one_per_period ON subscription_invoices (subscription_id, expected_period_start) WHERE status <> 'void'");

        Schema::create('subscription_payments', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('business_id');
            $table->uuid('subscription_invoice_id');
            $table->unsignedBigInteger('amount_minor');
            $table->string('currency', 3)->default('PKR');
            $table->string('collection_method', 24)->default('manual_transfer');
            $table->string('provider', 32)->nullable();
            $table->string('provider_reference', 120)->nullable();
            $table->string('payment_method', 32);                              // from the active receiving accounts
            $table->string('external_reference', 120);
            $table->string('reference_key', 160);                              // ReferenceClaimLock::key
            $table->string('status', 24)->default('pending_verification');     // pending_verification | verified | rejected | reversed
            $table->uuid('accepted_plan_version_id');
            $table->unsignedBigInteger('accepted_amount_minor');
            $table->timestamp('accepted_at');
            $table->uuid('submitted_by_id');
            $table->timestamp('submitted_at');
            $table->uuid('verified_by_id')->nullable();
            $table->timestamp('verified_at')->nullable();
            $table->unsignedBigInteger('verified_amount_minor')->nullable();
            $table->uuid('rejected_by_id')->nullable();
            $table->timestamp('rejected_at')->nullable();
            $table->string('reject_reason', 500)->nullable();
            $table->uuid('reversed_by_id')->nullable();
            $table->timestamp('reversed_at')->nullable();
            $table->string('reverse_reason', 500)->nullable();
            $table->string('proof_disk', 32)->nullable();
            $table->string('proof_path', 255)->nullable();
            $table->string('proof_mime', 100)->nullable();
            $table->unsignedBigInteger('proof_size')->nullable();
            $table->string('proof_sha256', 64)->nullable();
            $table->string('idempotency_key', 120);
            $table->timestamps();
            $table->foreign('business_id')->references('id')->on('businesses')->cascadeOnDelete();
            $table->foreign('subscription_invoice_id')->references('id')->on('subscription_invoices')->restrictOnDelete();
            $table->unique(['business_id', 'idempotency_key']);
            $table->index(['business_id', 'status']);
        });
        // Exactly one live (pending or verified) payment per invoice, and a bank reference is claimed once unless the claim was rejected.
        DB::statement("CREATE UNIQUE INDEX subscription_payments_one_live ON subscription_payments (subscription_invoice_id) WHERE status IN ('pending_verification','verified')");
        DB::statement("CREATE UNIQUE INDEX subscription_payments_reference_claim ON subscription_payments (reference_key) WHERE status <> 'rejected'");

        Schema::create('subscription_periods', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('business_id');
            $table->uuid('subscription_id');
            $table->uuid('plan_version_id');
            $table->timestamp('starts_at');
            $table->timestamp('ends_at');
            $table->string('source', 16);                                      // payment | complimentary
            $table->uuid('subscription_payment_id')->nullable()->unique();     // one period per payment
            $table->string('reason', 500)->nullable();
            $table->uuid('created_by_id')->nullable();
            $table->timestamp('voided_at')->nullable();
            $table->uuid('voided_by_id')->nullable();
            $table->string('void_reason', 500)->nullable();
            $table->timestamps();
            $table->foreign('business_id')->references('id')->on('businesses')->cascadeOnDelete();
            $table->foreign('subscription_id')->references('id')->on('business_subscriptions')->restrictOnDelete();
            $table->foreign('plan_version_id')->references('id')->on('subscription_plan_versions')->restrictOnDelete();
            $table->foreign('subscription_payment_id')->references('id')->on('subscription_payments')->restrictOnDelete();
            $table->unique(['subscription_id', 'starts_at']);
            $table->index(['business_id', 'ends_at']);
        });

        Schema::create('subscription_payment_exceptions', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('business_id');
            $table->string('kind', 24);                                        // duplicate_transfer | incorrect_amount | overpayment | underpayment | unmatched_receipt
            $table->unsignedBigInteger('amount_minor');
            $table->string('reference_key', 160)->nullable();
            $table->uuid('related_invoice_id')->nullable();
            $table->uuid('related_payment_id')->nullable();
            $table->string('status', 12)->default('open');                     // open | resolved
            $table->string('resolution', 32)->nullable();                      // refunded_off_platform | closed_no_action | applied_to_pending_invoice
            $table->string('refund_reference', 120)->nullable();
            $table->string('reason', 500);
            $table->uuid('created_by_id');
            $table->uuid('resolved_by_id')->nullable();
            $table->uuid('confirmed_by_id')->nullable();                       // second administrator for an off-platform refund
            $table->timestamp('resolved_at')->nullable();
            $table->timestamps();
            $table->foreign('business_id')->references('id')->on('businesses')->cascadeOnDelete();
            $table->foreign('related_invoice_id')->references('id')->on('subscription_invoices')->restrictOnDelete();
            $table->foreign('related_payment_id')->references('id')->on('subscription_payments')->restrictOnDelete();
            $table->index(['business_id', 'status']);
        });
        DB::statement("CREATE UNIQUE INDEX subscription_exceptions_open_reference ON subscription_payment_exceptions (reference_key) WHERE status = 'open' AND reference_key IS NOT NULL");

        Schema::create('subscription_refunds', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('business_id');
            $table->uuid('subscription_payment_id')->nullable();
            $table->uuid('exception_id')->nullable();
            $table->unsignedBigInteger('amount_minor');
            $table->string('currency', 3)->default('PKR');
            $table->string('bank_reference', 120);
            $table->string('reference_key', 160)->unique();                    // a refund reference is claimed once, too
            $table->string('reason', 500);
            $table->uuid('requested_by_id');
            $table->uuid('approved_by_id');                                    // second approver
            $table->timestamps();
            $table->foreign('business_id')->references('id')->on('businesses')->cascadeOnDelete();
            $table->foreign('subscription_payment_id')->references('id')->on('subscription_payments')->restrictOnDelete();
            $table->foreign('exception_id')->references('id')->on('subscription_payment_exceptions')->restrictOnDelete();
        });

        Schema::create('subscription_status_transitions', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('business_id');
            $table->uuid('subscription_id');
            $table->unsignedBigInteger('sequence');
            $table->string('from_state', 16)->nullable();
            $table->string('to_state', 16);
            $table->string('cause', 64);
            $table->timestamp('at');
            $table->timestamps();
            $table->foreign('business_id')->references('id')->on('businesses')->cascadeOnDelete();
            $table->foreign('subscription_id')->references('id')->on('business_subscriptions')->cascadeOnDelete();
            $table->unique(['business_id', 'sequence']);
        });

        Schema::create('business_feature_grants', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('business_id');
            $table->string('feature_key', 64);
            $table->string('reason', 500);
            $table->timestamp('expires_at');
            $table->uuid('granted_by_id');
            $table->timestamp('revoked_at')->nullable();
            $table->uuid('revoked_by_id')->nullable();
            $table->string('revoke_reason', 500)->nullable();
            $table->timestamps();
            $table->foreign('business_id')->references('id')->on('businesses')->cascadeOnDelete();
            $table->index(['business_id', 'feature_key']);
        });

        $this->addPostgresExclusion();
    }

    public function down(): void
    {
        $live = Schema::hasTable('subscription_periods') && DB::table('subscription_periods')->exists()
            || Schema::hasTable('subscription_payments') && DB::table('subscription_payments')->exists()
            || Schema::hasTable('subscription_invoices') && DB::table('subscription_invoices')->exists();
        if ($live) {
            throw new RuntimeException('Refusing to roll back: subscription invoices, payments or coverage periods exist. Correct them with reversals and voids, never by dropping the records.');
        }
        foreach (['business_feature_grants', 'subscription_status_transitions', 'subscription_refunds', 'subscription_payment_exceptions', 'subscription_periods',
            'subscription_payments', 'subscription_invoices', 'subscription_invoice_counters', 'business_subscriptions'] as $table) {
            Schema::dropIfExists($table);
        }
    }

    /** Coverage periods of one subscription can never overlap (PostgreSQL only, where btree_gist is available; the service also checks). */
    private function addPostgresExclusion(): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            return;
        }
        $available = DB::selectOne("select 1 as ok from pg_available_extensions where name = 'btree_gist'");
        if ($available === null) {
            return;
        }
        try {
            DB::transaction(function (): void {                                // a savepoint: a refusal must not abort the migration
                DB::statement('CREATE EXTENSION IF NOT EXISTS btree_gist');
                DB::statement("ALTER TABLE subscription_periods ADD CONSTRAINT subscription_periods_no_overlap EXCLUDE USING gist (subscription_id WITH =, tsrange(starts_at, ends_at) WITH &&) WHERE (voided_at IS NULL)");
            });
        } catch (Throwable $e) {
            // Left to the service-level check and the concurrency tests when the extension cannot be created.
        }
    }
};
