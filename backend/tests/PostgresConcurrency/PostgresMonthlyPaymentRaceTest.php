<?php

namespace Tests\PostgresConcurrency;

use App\Models\Business;
use App\Models\BusinessMember;
use App\Models\BusinessSubscription;
use App\Models\CommercialReceivingAccount;
use App\Models\SubscriptionInvoice;
use App\Models\SubscriptionPayment;
use App\Models\SubscriptionPeriod;
use App\Models\SubscriptionPlan;
use App\Models\SubscriptionPlanVersion;
use App\Models\User;
use App\Models\WalletTopUp;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Monthly billing Phase 3 payments on REAL PostgreSQL (disposable container only): genuinely concurrent processes prove one live payment
 * per invoice, exactly one period and one paid transition under concurrent verification, one winner for a bank reference used on the
 * subscription and wallet paths at once, and the database triggers on every write path. The shared database is not refreshed; each test
 * builds its own uniquely named rows.
 */
class PostgresMonthlyPaymentRaceTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('pgsql', config('database.default'));
        $this->assertSame('orderpilot_concurrency_test', config('database.connections.pgsql.database'));
        config(['commercial_billing.prepaid_enabled' => true, 'commercial_billing.payment_proof_disk' => null, 'filesystems.default' => 'local']);
        if (! Schema::hasTable('payment_worker_barriers')) {
            Schema::create('payment_worker_barriers', function (Blueprint $table) {
                $table->string('barrier');
                $table->uuid('worker_id');
                $table->timestamp('created_at');
                $table->primary(['barrier', 'worker_id']);
            });
        }
        foreach (['bank_transfer' => ['provider_name' => 'PG Bank', 'iban' => 'PK00PGTEST0000000001'], 'jazzcash' => ['account_number' => '03001234567']] as $method => $extra) {
            if (! CommercialReceivingAccount::query()->where('method', $method)->where('is_active', true)->exists()) {
                CommercialReceivingAccount::query()->create(['method' => $method, 'label' => 'PG '.$method, 'account_title' => 'OrderPilot Pvt Ltd', 'is_active' => true, 'display_order' => 0] + $extra);
            }
        }
    }

    private function business(): Business
    {
        return Business::create([
            'name' => 'PG Pay '.uniqid(), 'slug' => 'pg-pay-'.uniqid(), 'type' => 'restaurant', 'phone' => '+923001234567',
            'currency' => 'PKR', 'timezone' => 'UTC', 'is_active' => true, 'approval_status' => 'approved',
        ]);
    }

    /** @return array{0: Business, 1: User, 2: SubscriptionInvoice} */
    private function monthly(int $amount = 250000): array
    {
        $business = $this->business();
        $owner = User::factory()->create();
        BusinessMember::create(['business_id' => $business->id, 'user_id' => $owner->id, 'role' => 'owner', 'is_active' => true]);
        $plan = SubscriptionPlan::query()->create(['slug' => 'pg-'.Str::lower(Str::random(10)), 'internal_name' => 'PG', 'status' => 'published', 'visibility' => 'public']);
        $version = SubscriptionPlanVersion::query()->create(['plan_id' => $plan->id, 'version' => 1, 'name' => 'PG', 'price_minor' => $amount, 'currency' => 'PKR', 'interval' => 'month', 'features' => [], 'limits' => [], 'status' => 'published', 'published_at' => now()]);
        $sub = BusinessSubscription::query()->create(['business_id' => $business->id, 'plan_id' => $plan->id, 'plan_version_id' => $version->id, 'started_at' => now()->subDays(20), 'anchor_day' => 1, 'timezone' => 'UTC', 'current_guard' => 'current']);
        $invoice = SubscriptionInvoice::query()->create([
            'invoice_number' => 'PG-'.Str::upper(Str::random(12)), 'business_id' => $business->id, 'subscription_id' => $sub->id, 'plan_version_id' => $version->id,
            'plan_snapshot' => ['name' => 'PG'], 'amount_minor' => $amount, 'currency' => 'PKR', 'kind' => 'initial', 'expected_period_start' => now()->addDays(2),
            'issued_at' => now()->subDay(), 'due_at' => now()->addDays(5), 'status' => 'open', 'terms_changed' => false, 'issue_key' => 'pg-'.Str::uuid(),
        ]);

        return [$business, $owner, $invoice];
    }

    /** @return array<string, mixed> */
    private function submitJob(Business $business, User $owner, SubscriptionInvoice $invoice, string $reference, ?string $proofSalt = null): array
    {
        return ['proof_salt' => $proofSalt, 'action' => 'submit', 'business_id' => $business->id, 'invoice_id' => $invoice->id, 'actor_id' => (string) $owner->id, 'in' => [
            'amount_minor' => (int) $invoice->amount_minor, 'receiving_account_id' => (string) CommercialReceivingAccount::query()->where('method', 'bank_transfer')->where('is_active', true)->value('id'),
            'reference' => $reference, 'accepted_plan_version_id' => (string) $invoice->plan_version_id, 'accepted_amount_minor' => (int) $invoice->amount_minor,
            'idempotency_key' => 'k-'.Str::uuid(),
        ]];
    }

    /**
     * @param  list<array<string, mixed>>  $jobs
     * @return list<array<string, mixed>>
     */
    private function workers(array $jobs): array
    {
        $barrier = 'pay-'.str_replace('-', '', (string) Str::uuid());
        $processes = [];
        foreach ($jobs as $job) {
            $command = [PHP_BINARY, __DIR__.'/monthly_payment_worker.php', base64_encode(json_encode($job, JSON_THROW_ON_ERROR)), $barrier, (string) count($jobs)];
            $process = proc_open($command, [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes, base_path());
            $this->assertIsResource($process);
            fclose($pipes[0]);
            $processes[] = [$process, $pipes];
        }
        $results = [];
        foreach ($processes as [$process, $pipes]) {
            $stdout = stream_get_contents($pipes[1]);
            $stderr = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $exit = proc_close($process);
            $results[] = json_decode($stdout ?: json_encode(['ok' => false, 'error' => $stderr ?: "worker exit {$exit}"]), true) ?? ['ok' => false, 'error' => 'unparsable: '.$stdout.$stderr];
        }
        DB::table('payment_worker_barriers')->where('barrier', $barrier)->delete();

        return $results;
    }

    public function test_concurrent_submissions_on_one_invoice_leave_exactly_one_live_payment(): void
    {
        [$business, $owner, $invoice] = $this->monthly();
        $jobs = [];
        foreach (range(1, 5) as $i) {
            $jobs[] = $this->submitJob($business, $owner, $invoice, 'RACE-LIVE-'.$i.'-'.random_int(1000, 9999));   // different reference AND key each
        }

        $results = $this->workers($jobs);

        foreach ($results as $r) {
            $this->assertTrue($r['ok'], json_encode($r));
        }
        $this->assertCount(1, array_filter($results, fn ($r) => isset($r['result']['payment_id'])), 'exactly one submission won: '.json_encode($results));
        $this->assertCount(4, array_filter($results, fn ($r) => ($r['refused'] ?? null) === 'SUBSCRIPTION_PAYMENT_ALREADY_PENDING'));
        $this->assertSame(1, SubscriptionPayment::query()->where('subscription_invoice_id', $invoice->id)->whereIn('status', ['pending_verification', 'verified'])->count());
        $this->assertSame(1, SubscriptionPayment::query()->where('subscription_invoice_id', $invoice->id)->count());
    }

    public function test_concurrent_identical_submissions_with_one_idempotency_key_create_one_payment(): void
    {
        [$business, $owner, $invoice] = $this->monthly();
        $job = $this->submitJob($business, $owner, $invoice, 'IDEM-RACE-'.random_int(1000, 9999));

        $results = $this->workers([$job, $job, $job]);

        foreach ($results as $r) {
            $this->assertTrue($r['ok'], json_encode($r));
            $this->assertArrayHasKey('result', $r, json_encode($r));
        }
        $this->assertCount(1, array_unique(array_column(array_column($results, 'result'), 'payment_id')));
        $this->assertSame(1, SubscriptionPayment::query()->where('subscription_invoice_id', $invoice->id)->count());
        $this->assertSame(1, count(array_filter($results, fn ($r) => $r['result']['replayed'] === false)));
    }

    public function test_concurrent_verifications_create_exactly_one_period_and_one_paid_transition(): void
    {
        [$business, $owner, $invoice] = $this->monthly();
        $payment = $this->pendingPayment($business, $owner, $invoice, 'VERIFY-RACE-'.random_int(1000, 9999));
        $admins = [User::factory()->create(['is_superadmin' => true]), User::factory()->create(['is_superadmin' => true]), User::factory()->create(['is_superadmin' => true]), User::factory()->create(['is_superadmin' => true])];

        $results = $this->workers(array_map(fn (User $a) => ['action' => 'verify', 'payment_id' => $payment->id, 'actor_id' => (string) $a->id, 'amount' => 250000], $admins));

        foreach ($results as $r) {
            $this->assertTrue($r['ok'], json_encode($r));
            $this->assertSame('verified', $r['result']['status']);
        }
        $this->assertSame(1, SubscriptionPeriod::query()->where('subscription_payment_id', $payment->id)->count());
        $this->assertSame(1, SubscriptionPeriod::query()->where('subscription_id', $invoice->subscription_id)->count());
        $this->assertSame('paid', $invoice->refresh()->status);
        $this->assertSame(1, \App\Models\CommercialAuditRecord::withoutGlobalScopes()->where('action', 'subscription_payment_verified')->where('auditable_id', $payment->id)->count());
        $this->assertContains((string) $payment->refresh()->verified_by_id, array_map(fn ($a) => (string) $a->id, $admins));
    }

    public function test_a_reference_used_at_once_on_the_subscription_and_wallet_paths_has_one_winner(): void
    {
        foreach (range(1, 3) as $round) {
            [$business, $owner, $invoice] = $this->monthly();
            $payg = $this->business();
            // A genuinely new restaurant made prepaid the normal way: the top-up checks the commercial model, not a bare mode row.
            config(['commercial_billing.prepaid_enabled' => true]);
            $this->assertNotNull(app(\App\Domain\CommercialBilling\BillingModeService::class)->assignToNewBusiness($payg), 'The wallet-side restaurant must be prepaid.');
            $this->assertTrue(app(\App\Domain\CommercialBilling\BillingModeService::class)->isPrepaid((string) $payg->id));
            $paygOwner = User::factory()->create();
            BusinessMember::create(['business_id' => $payg->id, 'user_id' => $paygOwner->id, 'role' => 'owner', 'is_active' => true]);
            $reference = 'XPATH-'.$round.'-'.random_int(100000, 999999);

            $results = $this->workers([
                $this->submitJob($business, $owner, $invoice, $reference),
                ['action' => 'topup', 'business_id' => $payg->id, 'actor_id' => (string) $paygOwner->id, 'reference' => $reference],
            ]);

            foreach ($results as $r) {
                $this->assertTrue($r['ok'], json_encode($r));
            }
            $key = 'bank_transfer:'.strtoupper(str_replace('-', '', $reference));
            $subscription = SubscriptionPayment::query()->where('reference_key', $key)->where('status', '!=', 'rejected')->count();
            $wallet = WalletTopUp::withoutGlobalScopes()->where('reference_key', $key)->count();
            $this->assertSame(1, $subscription + $wallet, "round {$round}: exactly one path holds the reference: ".json_encode($results));
            $this->assertCount(1, array_filter($results, fn ($r) => in_array($r['refused'] ?? null, ['PAYMENT_REFERENCE_ALREADY_CLAIMED', 'WALLET_TOPUP_DUPLICATE'], true)), 'the other path was refused as a duplicate: '.json_encode($results));
        }
    }

    public function test_two_restaurants_racing_for_one_reference_on_the_subscription_path_have_one_winner(): void
    {
        [$ba, $oa, $ia] = $this->monthly();
        [$bb, $ob, $ib] = $this->monthly();
        $reference = 'TWOSUB-'.random_int(100000, 999999);

        $results = $this->workers([$this->submitJob($ba, $oa, $ia, $reference), $this->submitJob($bb, $ob, $ib, $reference)]);

        foreach ($results as $r) {
            $this->assertTrue($r['ok'], json_encode($r));
        }
        $this->assertCount(1, array_filter($results, fn ($r) => isset($r['result']['payment_id'])), json_encode($results));
        $this->assertCount(1, array_filter($results, fn ($r) => ($r['refused'] ?? null) === 'PAYMENT_REFERENCE_ALREADY_CLAIMED'));
    }

    public function test_two_restaurants_racing_with_one_screenshot_and_different_references_have_one_winner(): void
    {
        // QA-BILL-1: the same file (same SHA-256) presented for two invoices at once: the proof lock and the unique proof_key let one win.
        foreach (range(1, 3) as $round) {
            [$ba, $oa, $ia] = $this->monthly();
            [$bb, $ob, $ib] = $this->monthly();
            $salt = 'shared-proof-'.Str::uuid();

            $results = $this->workers([
                $this->submitJob($ba, $oa, $ia, 'PROOF-A-'.$round.'-'.random_int(100000, 999999), $salt),
                $this->submitJob($bb, $ob, $ib, 'PROOF-B-'.$round.'-'.random_int(100000, 999999), $salt),
            ]);

            foreach ($results as $r) {
                $this->assertTrue($r['ok'], json_encode($r));
            }
            $this->assertCount(1, array_filter($results, fn ($r) => isset($r['result']['payment_id'])), "round {$round}: ".json_encode($results));
            $this->assertCount(1, array_filter($results, fn ($r) => ($r['refused'] ?? null) === 'SUBSCRIPTION_PAYMENT_PROOF_ALREADY_USED'), json_encode($results));
            $this->assertSame(1, SubscriptionPayment::query()->whereIn('subscription_invoice_id', [$ia->id, $ib->id])->count());
        }
    }

    public function test_one_screenshot_used_at_once_on_the_subscription_and_wallet_paths_has_one_winner(): void
    {
        foreach (range(1, 3) as $round) {
            [$business, $owner, $invoice] = $this->monthly();
            $payg = $this->business();
            // A genuinely new restaurant made prepaid the normal way: the top-up checks the commercial model, not a bare mode row.
            config(['commercial_billing.prepaid_enabled' => true]);
            $this->assertNotNull(app(\App\Domain\CommercialBilling\BillingModeService::class)->assignToNewBusiness($payg), 'The wallet-side restaurant must be prepaid.');
            $this->assertTrue(app(\App\Domain\CommercialBilling\BillingModeService::class)->isPrepaid((string) $payg->id));
            $paygOwner = User::factory()->create();
            BusinessMember::create(['business_id' => $payg->id, 'user_id' => $paygOwner->id, 'role' => 'owner', 'is_active' => true]);
            $salt = 'xpath-proof-'.Str::uuid();

            $results = $this->workers([
                $this->submitJob($business, $owner, $invoice, 'XPROOF-S-'.$round.'-'.random_int(100000, 999999), $salt),
                ['action' => 'topup', 'business_id' => $payg->id, 'actor_id' => (string) $paygOwner->id, 'reference' => 'XPROOF-W-'.$round.'-'.random_int(100000, 999999), 'proof_salt' => $salt],
            ]);

            foreach ($results as $r) {
                $this->assertTrue($r['ok'], json_encode($r));
            }
            $subscription = SubscriptionPayment::query()->where('subscription_invoice_id', $invoice->id)->count();
            $wallet = WalletTopUp::withoutGlobalScopes()->where('business_id', $payg->id)->count();
            $this->assertSame(1, $subscription + $wallet, "round {$round}: exactly one path holds the screenshot: ".json_encode($results));
            $this->assertCount(1, array_filter($results, fn ($r) => in_array($r['refused'] ?? null, ['SUBSCRIPTION_PAYMENT_PROOF_ALREADY_USED', 'WALLET_TOPUP_DUPLICATE'], true)), json_encode($results));
        }
    }

    public function test_the_database_refuses_self_verification_a_wrong_amount_and_a_second_live_payment_on_every_write_path(): void
    {
        [$business, $owner, $invoice] = $this->monthly();
        $payment = $this->pendingPayment($business, $owner, $invoice, 'DBGUARD-'.random_int(1000, 9999));

        $refused = function (callable $write, string $needle) {
            DB::beginTransaction();
            try {
                $write();
                $this->fail("expected the database to refuse ({$needle})");
            } catch (QueryException $e) {
                $this->assertStringContainsString($needle, $e->getMessage());
            } finally {
                DB::rollBack();
            }
        };
        $refused(fn () => DB::table('subscription_payments')->where('id', $payment->id)->update(['status' => 'verified', 'verified_by_id' => $owner->id, 'verified_amount_minor' => 250000]), 'SUBSCRIPTION_PAYMENT_SEPARATION_OF_DUTIES');
        $refused(fn () => DB::table('subscription_payments')->where('id', $payment->id)->update(['status' => 'verified', 'verified_by_id' => (string) Str::uuid(), 'verified_amount_minor' => 249999]), 'SUBSCRIPTION_PAYMENT_SEPARATION_OF_DUTIES');
        $refused(fn () => SubscriptionPayment::query()->create(array_merge($payment->only(['business_id', 'subscription_invoice_id', 'amount_minor', 'currency', 'payment_method', 'accepted_plan_version_id', 'accepted_amount_minor', 'submitted_by_id']),
            ['external_reference' => 'DBGUARD-OTHER-1', 'reference_key' => 'bank_transfer:DBGUARDOTHER1', 'accepted_at' => now(), 'submitted_at' => now(), 'idempotency_key' => 'x-'.Str::uuid()])), 'subscription_payments_one_live');
        $refused(fn () => \App\Models\SubscriptionRefund::query()->create(['business_id' => $business->id, 'amount_minor' => 1, 'bank_reference' => 'SAME-1234', 'reference_key' => 'bank_transfer:SAME1234', 'reason' => 'x', 'requested_by_id' => $owner->id, 'approved_by_id' => $owner->id]), 'SUBSCRIPTION_REFUND_SAME_ACTOR');
        $this->assertSame('pending_verification', $payment->refresh()->status);
    }

    private function pendingPayment(Business $business, User $owner, SubscriptionInvoice $invoice, string $reference): SubscriptionPayment
    {
        return SubscriptionPayment::query()->create([
            'business_id' => $business->id, 'subscription_invoice_id' => $invoice->id, 'amount_minor' => $invoice->amount_minor, 'currency' => 'PKR', 'payment_method' => 'bank_transfer',
            'external_reference' => $reference, 'reference_key' => 'bank_transfer:'.strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $reference)), 'status' => 'pending_verification',
            'accepted_plan_version_id' => $invoice->plan_version_id, 'accepted_amount_minor' => $invoice->amount_minor, 'accepted_at' => now(), 'submitted_by_id' => $owner->id, 'submitted_at' => now(),
            'idempotency_key' => 'seed-'.Str::uuid(),
        ]);
    }
}
