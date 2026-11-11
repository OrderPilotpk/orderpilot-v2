<?php

namespace Tests\Feature;

use App\Domain\Billing\Contracts\BillingNotificationTransportInterface;
use App\Domain\Billing\Events\BillingDomainEvent;
use App\Domain\Billing\Events\MonthlyInvoiceIssuedEvent;
use App\Domain\Billing\Events\MonthlyPaymentVerifiedEvent;
use App\Domain\Billing\Events\MonthlyTrialStartedEvent;
use App\Domain\Billing\Events\PpoPaymentVerifiedEvent;
use App\Domain\Billing\Events\PpoStatementBillReadyEvent;
use App\Domain\Billing\Events\PpoStatementDueEvent;
use App\Domain\Billing\Events\PpoStatementOverdueEvent;
use App\Domain\Billing\Services\BillingNotificationOutboxDispatcherService;
use App\Domain\Billing\Services\BillingNotificationOutboxService;
use App\Domain\Billing\Services\BillingRecipientResolverService;
use App\Domain\Billing\Transports\NullBillingNotificationTransport;
use App\Domain\CommercialBilling\CommercialBillingReminderService;
use App\Domain\CommercialBilling\CommercialPaymentService;
use App\Enums\BusinessMemberRole;
use App\Models\BillingNotificationOutbox;
use App\Models\Business;
use App\Models\BusinessBillingContract;
use App\Models\BusinessBillingStatement;
use App\Models\BusinessMember;
use App\Models\BusinessSubscription;
use App\Models\CommercialPayment;
use App\Models\CommercialReceivingAccount;
use App\Models\Plan;
use App\Models\SubscriptionInvoice;
use App\Models\SubscriptionPayment;
use App\Models\SubscriptionPlanVersion;
use App\Models\User;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class BillingNotificationOutboxTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function flushAfterCommitCallbacks(): void
    {
        if ($this->app->bound('db.transactions')) {
            $manager = $this->app->make('db.transactions');
            foreach ($manager->getPendingTransactions() as $tx) {
                $tx->executeCallbacks();
            }
        }
    }

    private function dispatchBillingEvent(BillingDomainEvent $event): void
    {
        event($event);
        $this->flushAfterCommitCallbacks();
    }

    private function createBusinessWithOwner(string $name = 'Test Restaurant', ?string $email = null): array
    {
        $unique = uniqid();
        $randomPhone = '+923'.rand(100000000, 999999999);
        $business = Business::create([
            'name' => $name,
            'slug' => Str::slug($name).'-'.$unique,
            'type' => 'restaurant',
            'phone' => $randomPhone,
            'is_active' => true,
            'currency' => 'PKR',
            'timezone' => 'Asia/Karachi',
        ]);

        $owner = User::create([
            'name' => 'Owner '.$unique,
            'email' => $email ?? ('owner-'.$unique.'@example.com'),
            'password' => bcrypt('Password!123'),
            'phone' => $randomPhone,
        ]);

        BusinessMember::create([
            'business_id' => $business->id,
            'user_id' => $owner->id,
            'role' => BusinessMemberRole::OWNER,
            'is_active' => true,
        ]);

        return [$business, $owner];
    }

    /*
    |--------------------------------------------------------------------------
    | AFTER-COMMIT CREATION & ROLLBACK SAFETY
    |--------------------------------------------------------------------------
    */

    public function test_after_commit_event_dispatching_does_not_fire_on_rollback(): void
    {
        [$business, $owner] = $this->createBusinessWithOwner();

        DB::beginTransaction();

        $statement = BusinessBillingStatement::create([
            'business_id' => $business->id,
            'statement_number' => 'STMT-ROLLBACK-001',
            'period_start' => now()->subDays(7),
            'period_end' => now(),
            'statement_status' => BusinessBillingStatement::STATUS_FINALIZED,
            'currency' => 'PKR',
            'gross_fee_minor' => 150000,
            'final_payable_minor' => 150000,
            'outstanding_minor' => 150000,
            'due_at' => now()->addDays(7),
        ]);

        event(new PpoStatementBillReadyEvent($statement));

        DB::rollBack();

        $this->flushAfterCommitCallbacks();

        $this->assertEquals(0, BillingNotificationOutbox::count());
    }

    public function test_after_commit_event_creates_outbox_entries_on_commit(): void
    {
        [$business, $owner] = $this->createBusinessWithOwner();

        DB::beginTransaction();

        $statement = BusinessBillingStatement::create([
            'business_id' => $business->id,
            'statement_number' => 'STMT-COMMIT-001',
            'period_start' => now()->subDays(7),
            'period_end' => now(),
            'statement_status' => BusinessBillingStatement::STATUS_FINALIZED,
            'currency' => 'PKR',
            'gross_fee_minor' => 200000,
            'final_payable_minor' => 200000,
            'outstanding_minor' => 200000,
            'due_at' => now()->addDays(7),
        ]);

        event(new PpoStatementBillReadyEvent($statement));

        DB::commit();

        $this->flushAfterCommitCallbacks();

        $outboxRecords = BillingNotificationOutbox::where('business_id', $business->id)->get();
        $this->assertNotEmpty($outboxRecords);

        foreach ($outboxRecords as $record) {
            $this->assertEquals('queued', $record->status);
            $this->assertEquals('pay_per_order', $record->billing_model);
            $this->assertEquals('ppo.statement.bill_ready', $record->event_type);
            $this->assertEquals($statement->id, $record->entity_id);
            $this->assertEquals(200000, $record->payload['final_payable_minor']);
            $this->assertNotNull($record->dedupe_key);
        }
    }

    /*
    |--------------------------------------------------------------------------
    | DEDUPLICATION TESTS
    |--------------------------------------------------------------------------
    */

    public function test_outbox_deduplication_prevents_duplicate_entries(): void
    {
        [$business, $owner] = $this->createBusinessWithOwner();

        $statement = BusinessBillingStatement::create([
            'business_id' => $business->id,
            'statement_number' => 'STMT-DEDUPE-001',
            'period_start' => now()->subDays(7),
            'period_end' => now(),
            'statement_status' => BusinessBillingStatement::STATUS_FINALIZED,
            'currency' => 'PKR',
            'gross_fee_minor' => 50000,
            'final_payable_minor' => 50000,
            'outstanding_minor' => 50000,
            'due_at' => now()->addDays(7),
        ]);

        $outboxService = app(BillingNotificationOutboxService::class);

        $event = new PpoStatementBillReadyEvent($statement);

        $firstBatch = $outboxService->enqueue($event);
        $this->assertNotEmpty($firstBatch);
        $initialCount = BillingNotificationOutbox::count();

        // Enqueue identical event second time
        $secondBatch = $outboxService->enqueue($event);

        $this->assertEquals($initialCount, BillingNotificationOutbox::count());
    }

    /*
    |--------------------------------------------------------------------------
    | DISPATCHER & REPEATED EXECUTION (IDEMPOTENCY)
    |--------------------------------------------------------------------------
    */

    public function test_outbox_processor_marks_sent_idempotently(): void
    {
        [$business, $owner] = $this->createBusinessWithOwner();

        // Bind a live-simulating transport for verifying successful delivery state transitions
        $liveTransport = new class implements BillingNotificationTransportInterface {
            public function send(BillingNotificationOutbox $outbox): array {
                return ['success' => true, 'suppressed' => false, 'external_id' => 'provider-live-'.Str::uuid()->toString(), 'error' => null];
            }
        };
        $this->app->instance(BillingNotificationTransportInterface::class, $liveTransport);

        $statement = BusinessBillingStatement::create([
            'business_id' => $business->id,
            'statement_number' => 'STMT-DISPATCH-001',
            'period_start' => now()->subDays(7),
            'period_end' => now(),
            'statement_status' => BusinessBillingStatement::STATUS_FINALIZED,
            'currency' => 'PKR',
            'gross_fee_minor' => 80000,
            'final_payable_minor' => 80000,
            'outstanding_minor' => 80000,
            'due_at' => now()->addDays(7),
        ]);

        $this->dispatchBillingEvent(new PpoStatementBillReadyEvent($statement));

        $dispatcher = app(BillingNotificationOutboxDispatcherService::class);

        $firstRun = $dispatcher->processPending();
        $this->assertGreaterThan(0, $firstRun['sent']);
        $this->assertEquals(0, $firstRun['failed']);

        // Check records updated
        $records = BillingNotificationOutbox::where('business_id', $business->id)->get();
        foreach ($records as $record) {
            $this->assertEquals(BillingNotificationOutbox::STATUS_SENT, $record->status);
            $this->assertNotNull($record->sent_at);
            $this->assertEquals(1, $record->attempts);
        }

        // Re-run dispatcher: should find 0 pending
        $secondRun = $dispatcher->processPending();
        $this->assertEquals(0, $secondRun['sent']);
        $this->assertEquals(0, $secondRun['processed']);
    }

    public function test_null_transport_never_claims_delivery_and_suppresses_truthfully(): void
    {
        [$business, $owner] = $this->createBusinessWithOwner();

        $statement = BusinessBillingStatement::create([
            'business_id' => $business->id,
            'statement_number' => 'STMT-NULL-001',
            'period_start' => now()->subDays(7),
            'period_end' => now(),
            'statement_status' => BusinessBillingStatement::STATUS_FINALIZED,
            'currency' => 'PKR',
            'gross_fee_minor' => 80000,
            'final_payable_minor' => 80000,
            'outstanding_minor' => 80000,
            'due_at' => now()->addDays(7),
        ]);

        $this->dispatchBillingEvent(new PpoStatementBillReadyEvent($statement));

        // Use the system-default Null transport
        $dispatcher = app(BillingNotificationOutboxDispatcherService::class);

        $firstRun = $dispatcher->processPending();
        $this->assertEquals(0, $firstRun['sent'], 'Null transport must NEVER claim sent delivery');
        $this->assertGreaterThan(0, $firstRun['suppressed']);

        $records = BillingNotificationOutbox::where('business_id', $business->id)->get();
        foreach ($records as $record) {
            $this->assertEquals(BillingNotificationOutbox::STATUS_SUPPRESSED, $record->status);
            $this->assertNull($record->sent_at, 'sent_at must remain null for simulated/disabled transports');
            $this->assertStringContainsString('CHANNEL_DISABLED', (string) $record->suppression_reason);
        }

        // Verify scheduler rerun every 5 minutes does not re-process or create false records
        $secondRun = $dispatcher->processPending();
        $this->assertEquals(0, $secondRun['processed']);
        $this->assertEquals(0, $secondRun['sent']);
    }

    /*
    |--------------------------------------------------------------------------
    | FINANCIAL PREFLIGHT SUPPRESSION TESTS
    |--------------------------------------------------------------------------
    */

    public function test_overdue_reminder_suppressed_if_already_paid(): void
    {
        [$business, $owner] = $this->createBusinessWithOwner();

        $statement = BusinessBillingStatement::create([
            'business_id' => $business->id,
            'statement_number' => 'STMT-PAID-001',
            'period_start' => now()->subDays(14),
            'period_end' => now()->subDays(7),
            'statement_status' => BusinessBillingStatement::STATUS_FINALIZED,
            'currency' => 'PKR',
            'gross_fee_minor' => 100000,
            'final_payable_minor' => 100000,
            'outstanding_minor' => 100000,
            'due_at' => now()->subDays(3),
        ]);

        // Enqueue overdue reminder while unpaid
        $this->dispatchBillingEvent(new PpoStatementOverdueEvent($statement, 'overdue_3'));

        $queued = BillingNotificationOutbox::where('business_id', $business->id)->firstOrFail();
        $this->assertEquals(BillingNotificationOutbox::STATUS_QUEUED, $queued->status);

        // Restaurant pays statement before worker runs
        $statement->update([
            'settled_minor' => 100000,
            'outstanding_minor' => 0,
        ]);

        $dispatcher = app(BillingNotificationOutboxDispatcherService::class);
        $result = $dispatcher->processPending();

        $this->assertGreaterThan(0, $result['suppressed']);
        $this->assertEquals(0, $result['sent']);

        $queued->refresh();
        $this->assertEquals(BillingNotificationOutbox::STATUS_SUPPRESSED, $queued->status);
        $this->assertEquals('STATEMENT_ALREADY_PAID', $queued->suppression_reason);
    }

    public function test_overdue_reminder_suppressed_if_covered_by_full_pending_payment(): void
    {
        [$business, $owner] = $this->createBusinessWithOwner();

        $statement = BusinessBillingStatement::create([
            'business_id' => $business->id,
            'statement_number' => 'STMT-COVERED-001',
            'period_start' => now()->subDays(14),
            'period_end' => now()->subDays(7),
            'statement_status' => BusinessBillingStatement::STATUS_FINALIZED,
            'currency' => 'PKR',
            'gross_fee_minor' => 75000,
            'final_payable_minor' => 75000,
            'outstanding_minor' => 75000,
            'due_at' => now()->subDays(3),
        ]);

        // Enqueue overdue reminder
        $this->dispatchBillingEvent(new PpoStatementOverdueEvent($statement, 'overdue_3'));

        // Restaurant submitted payment that covers the full outstanding debt
        CommercialPayment::create([
            'business_id' => $business->id,
            'amount_minor' => 75000,
            'currency' => 'PKR',
            'payment_method' => 'bank_transfer',
            'status' => CommercialPayment::STATUS_PENDING,
            'submitted_at' => now(),
            'submitted_by_type' => 'user',
            'submitted_by_id' => $owner->id,
        ]);

        $dispatcher = app(BillingNotificationOutboxDispatcherService::class);
        $result = $dispatcher->processPending();

        $this->assertGreaterThan(0, $result['suppressed']);

        $record = BillingNotificationOutbox::where('business_id', $business->id)->firstOrFail();
        $this->assertEquals(BillingNotificationOutbox::STATUS_SUPPRESSED, $record->status);
        $this->assertEquals('STATEMENT_COVERED_BY_PENDING_PAYMENT', $record->suppression_reason);
    }

    public function test_monthly_invoice_overdue_suppressed_if_invoice_paid(): void
    {
        [$business, $owner] = $this->createBusinessWithOwner();

        $plan = Plan::create([
            'id' => 'plan-'.uniqid(),
            'name' => 'Test Plan',
            'slug' => 'test-plan-'.uniqid(),
            'currency' => 'PKR',
            'price_monthly' => 5000,
            'price_yearly' => 0,
            'max_staff_users' => 5,
            'is_public' => true,
            'is_active' => true,
        ]);
        $version = SubscriptionPlanVersion::create([
            'plan_id' => $plan->id,
            'version' => 1,
            'price_minor' => 500000,
            'currency' => 'PKR',
            'staff_limit' => 5,
            'features_snapshot' => ['ai_bot' => true],
            'effective_from' => now()->subMonth(),
            'created_by' => $owner->id,
            'reason' => 'Initial version',
        ]);

        $subscription = BusinessSubscription::create([
            'business_id' => $business->id,
            'plan_id' => $plan->id,
            'plan_version_id' => $version->id,
            'subscription_plan_version_id' => $version->id,
            'billing_anchor_day' => 1,
            'currency' => 'PKR',
            'status' => 'active',
            'current_period_start' => now()->subDays(10),
            'current_period_end' => now()->addDays(20),
            'current_guard' => 'current',
        ]);

        $invoice = SubscriptionInvoice::create([
            'business_id' => $business->id,
            'subscription_id' => $subscription->id,
            'plan_version_id' => $version->id,
            'invoice_number' => 'INV-SUPPRESS-001',
            'period_start' => now()->subDays(10),
            'period_end' => now()->addDays(20),
            'issued_at' => now()->subDays(10),
            'due_at' => now()->subDays(3),
            'finalized_at' => now()->subDays(10),
            'amount_minor' => 500000,
            'adjustments_minor' => 0,
            'final_payable_minor' => 500000,
            'outstanding_minor' => 500000,
            'settled_minor' => 0,
            'currency' => 'PKR',
            'invoice_status' => 'finalized',
            'collection_status' => 'unpaid',
            'plan_snapshot' => ['plan_id' => $plan->id, 'version_id' => $version->id],
            'receiving_accounts_snapshot' => [],
        ]);

        $this->dispatchBillingEvent(new MonthlyInvoiceIssuedEvent($invoice));

        $queued = BillingNotificationOutbox::where('entity_id', $invoice->id)->firstOrFail();

        // Invoice gets paid
        $invoice->update([
            'outstanding_minor' => 0,
            'settled_minor' => 500000,
            'collection_status' => 'paid',
        ]);

        // Manually trigger overdue event in outbox
        $dedupeKey = hash('sha256', "monthly.invoice.overdue_1:{$invoice->id}:email:{$owner->email}");
        $overdueOutbox = BillingNotificationOutbox::create([
            'business_id' => $business->id,
            'billing_model' => BusinessBillingContract::MODEL_MONTHLY_SUBSCRIPTION,
            'event_type' => 'monthly.invoice.overdue_1',
            'entity_type' => 'invoice',
            'entity_id' => $invoice->id,
            'channel' => 'email',
            'recipient_type' => 'owner',
            'recipient_address' => $owner->email,
            'dedupe_key' => $dedupeKey,
            'title' => 'Invoice Overdue',
            'payload' => ['invoice_number' => $invoice->invoice_number],
            'status' => BillingNotificationOutbox::STATUS_QUEUED,
        ]);

        $dispatcher = app(BillingNotificationOutboxDispatcherService::class);
        $dispatcher->processPending();

        $overdueOutbox->refresh();
        $this->assertEquals(BillingNotificationOutbox::STATUS_SUPPRESSED, $overdueOutbox->status);
        $this->assertEquals('INVOICE_ALREADY_PAID', $overdueOutbox->suppression_reason);
    }

    /*
    |--------------------------------------------------------------------------
    | RETRY AND FAILURE HANDLING
    |--------------------------------------------------------------------------
    */

    public function test_retry_and_backoff_on_transport_failure(): void
    {
        [$business, $owner] = $this->createBusinessWithOwner();

        $statement = BusinessBillingStatement::create([
            'business_id' => $business->id,
            'statement_number' => 'STMT-RETRY-001',
            'period_start' => now()->subDays(7),
            'period_end' => now(),
            'statement_status' => BusinessBillingStatement::STATUS_FINALIZED,
            'currency' => 'PKR',
            'gross_fee_minor' => 60000,
            'final_payable_minor' => 60000,
            'outstanding_minor' => 60000,
            'due_at' => now()->addDays(7),
        ]);

        $this->dispatchBillingEvent(new PpoStatementBillReadyEvent($statement));

        // Inject failing transport
        $nullTransport = new NullBillingNotificationTransport();
        $nullTransport->shouldFail = true;
        $nullTransport->failureMessage = 'Gateway timeout 504';
        $this->app->instance(BillingNotificationTransportInterface::class, $nullTransport);

        $dispatcher = app(BillingNotificationOutboxDispatcherService::class);

        // Attempt 1: should fail with exponential backoff
        $firstRun = $dispatcher->processPending();
        $this->assertGreaterThan(0, $firstRun['failed']);
        $this->assertEquals(0, $firstRun['sent']);

        $item = BillingNotificationOutbox::where('business_id', $business->id)->firstOrFail();
        $this->assertEquals(BillingNotificationOutbox::STATUS_FAILED, $item->status);
        $this->assertEquals(1, $item->attempts);
        $this->assertNotNull($item->next_attempt_at);
        $this->assertStringContainsString('504', $item->last_error);

        // Repeated run without advancing time: should NOT retry yet
        $immediateRun = $dispatcher->processPending();
        $this->assertEquals(0, $immediateRun['processed']);

        // Advance past retry delay (5 min)
        Carbon::setTestNow(now()->addMinutes(10));
        $secondRun = $dispatcher->processPending();
        $item->refresh();
        $this->assertEquals(2, $item->attempts);

        // Advance past second retry delay (10 min)
        Carbon::setTestNow(now()->addMinutes(25));
        $thirdRun = $dispatcher->processPending();
        $item->refresh();
        $this->assertEquals(3, $item->attempts);
        // max_attempts reached (3): should be exhausted (no next_attempt_at)
        $this->assertEquals(BillingNotificationOutbox::STATUS_FAILED, $item->status);
        $this->assertNull($item->next_attempt_at);
    }

    /*
    |--------------------------------------------------------------------------
    | TENANT ISOLATION & NO CROSS-TENANT DATA EXPOSURE
    |--------------------------------------------------------------------------
    */

    public function test_tenant_isolation_and_no_cross_tenant_recipient_leakage(): void
    {
        [$businessA, $ownerA] = $this->createBusinessWithOwner('Restaurant Alpha', 'alpha@orderpilot.pk');
        [$businessB, $ownerB] = $this->createBusinessWithOwner('Restaurant Beta', 'beta@orderpilot.pk');

        $statementA = BusinessBillingStatement::create([
            'business_id' => $businessA->id,
            'statement_number' => 'STMT-A-001',
            'period_start' => now()->subDays(7),
            'period_end' => now(),
            'statement_status' => BusinessBillingStatement::STATUS_FINALIZED,
            'currency' => 'PKR',
            'gross_fee_minor' => 30000,
            'final_payable_minor' => 30000,
            'outstanding_minor' => 30000,
            'due_at' => now()->addDays(7),
        ]);

        $this->dispatchBillingEvent(new PpoStatementBillReadyEvent($statementA));

        $records = BillingNotificationOutbox::where('business_id', $businessA->id)->get();
        foreach ($records as $record) {
            $this->assertEquals($businessA->id, $record->business_id);
            $this->assertNotEquals($ownerB->email, $record->recipient_address);
            $this->assertNotEquals($ownerB->phone, $record->recipient_address);
        }

        $bRecords = BillingNotificationOutbox::where('business_id', $businessB->id)->get();
        $this->assertCount(0, $bRecords);
    }

    /*
    |--------------------------------------------------------------------------
    | SANITIZATION: NO SENSITIVE PROOFS OR CREDENTIALS
    |--------------------------------------------------------------------------
    */

    public function test_no_sensitive_proof_or_credentials_in_outbox_payload(): void
    {
        [$business, $owner] = $this->createBusinessWithOwner();

        $payment = CommercialPayment::create([
            'business_id' => $business->id,
            'amount_minor' => 120000,
            'currency' => 'PKR',
            'payment_method' => 'bank_transfer',
            'status' => CommercialPayment::STATUS_PENDING,
            'submitted_at' => now(),
            'submitted_by_type' => 'user',
            'submitted_by_id' => $owner->id,
        ]);

        $customPayload = [
            'amount_minor' => 120000,
            'currency' => 'PKR',
            'proof_url' => 'https://s3.amazonaws.com/private/receipt.pdf',
            'proof_document_id' => '00000000-0000-0000-0000-000000000000',
            'secret_token' => 'super-secret-token',
        ];

        $event = new class($business->id, $payment->id, $customPayload) extends BillingDomainEvent {
            public function __construct(string $bizId, string $payId, array $payload) {
                parent::__construct(
                    businessId: $bizId,
                    billingModel: BusinessBillingContract::MODEL_PAY_PER_ORDER,
                    eventType: 'ppo.payment.submitted',
                    entityType: 'payment',
                    entityId: $payId,
                    payload: $payload
                );
            }
        };

        $outboxService = app(BillingNotificationOutboxService::class);
        $created = $outboxService->enqueue($event);

        $this->assertNotEmpty($created);
        foreach ($created as $item) {
            $payload = $item->payload;
            $this->assertArrayHasKey('amount_minor', $payload);
            $this->assertArrayNotHasKey('proof_url', $payload);
            $this->assertArrayNotHasKey('proof_document_id', $payload);
            $this->assertArrayNotHasKey('secret_token', $payload);
        }
    }

    /*
    |--------------------------------------------------------------------------
    | NOTIFICATION FAILURE RESILIENCE
    |--------------------------------------------------------------------------
    */

    public function test_financial_transactions_succeed_even_if_outbox_enqueuing_fails(): void
    {
        [$business, $owner] = $this->createBusinessWithOwner();

        CommercialReceivingAccount::create([
            'label' => 'Bank Account',
            'provider_name' => 'Meezan Bank',
            'account_title' => 'OrderPilot PK',
            'account_number' => '1234567890',
            'method' => 'bank_transfer',
            'instructions' => 'Pay here',
            'is_active' => true,
        ]);

        // Mock outbox service to throw an unexpected exception
        $mock = $this->createMock(BillingNotificationOutboxService::class);
        $mock->method('enqueue')->willThrowException(new \RuntimeException('Database disk full'));
        $this->app->instance(BillingNotificationOutboxService::class, $mock);

        $paymentService = app(CommercialPaymentService::class);

        // Payment submission must still succeed and commit without error!
        $payment = $paymentService->submit($business->id, [
            'amount_minor' => 45000,
            'currency' => 'PKR',
            'payment_method' => 'bank_transfer',
        ], $owner->id);

        $this->assertNotNull($payment->id);
        $this->assertEquals(CommercialPayment::STATUS_PENDING, $payment->status);
        $this->assertDatabaseHas('commercial_payments', [
            'id' => $payment->id,
            'amount_minor' => 45000,
        ]);
    }

    /*
    |--------------------------------------------------------------------------
    | ARTISAN COMMAND EXECUTION
    |--------------------------------------------------------------------------
    */

    public function test_artisan_process_outbox_command_runs_successfully(): void
    {
        [$business, $owner] = $this->createBusinessWithOwner();

        $statement = BusinessBillingStatement::create([
            'business_id' => $business->id,
            'statement_number' => 'STMT-CMD-001',
            'period_start' => now()->subDays(7),
            'period_end' => now(),
            'statement_status' => BusinessBillingStatement::STATUS_FINALIZED,
            'currency' => 'PKR',
            'gross_fee_minor' => 120000,
            'final_payable_minor' => 120000,
            'outstanding_minor' => 120000,
            'due_at' => now()->addDays(7),
        ]);

        $this->dispatchBillingEvent(new PpoStatementBillReadyEvent($statement));

        $exitCode = Artisan::call('billing:process-notification-outbox', ['--limit' => 50]);

        $this->assertEquals(0, $exitCode);
        $output = Artisan::output();
        $this->assertStringContainsString('Billing notification outbox processed:', $output);
        $this->assertStringContainsString('sent=', $output);
    }

    /*
    |--------------------------------------------------------------------------
    | AFTER-COMMIT RECONCILIATION & DURABILITY RECOVERY
    |--------------------------------------------------------------------------
    */

    public function test_after_commit_failure_preserves_financial_record_and_reconciliation_recovers_outbox(): void
    {
        [$business, $owner] = $this->createBusinessWithOwner();

        // 1. Simulate a finalized statement where outbox persistence was dropped due to a post-commit crash
        $statement = BusinessBillingStatement::create([
            'business_id' => $business->id,
            'statement_number' => 'STMT-RECON-001',
            'period_start' => now()->subDays(7),
            'period_end' => now(),
            'statement_status' => BusinessBillingStatement::STATUS_FINALIZED,
            'currency' => 'PKR',
            'gross_fee_minor' => 150000,
            'final_payable_minor' => 150000,
            'outstanding_minor' => 150000,
            'due_at' => now()->addDays(7),
        ]);

        // 2. Simulate a finalized monthly invoice where outbox persistence was dropped
        $plan = Plan::create([
            'id' => 'plan-'.uniqid(),
            'name' => 'Monthly Pro',
            'slug' => 'monthly-pro-'.uniqid(),
            'currency' => 'PKR',
            'price_monthly' => 5000,
            'price_yearly' => 0,
            'max_staff_users' => 5,
            'is_public' => true,
            'is_active' => true,
        ]);
        $version = SubscriptionPlanVersion::create([
            'plan_id' => $plan->id,
            'version' => 1,
            'price_minor' => 500000,
            'currency' => 'PKR',
            'staff_limit' => 5,
            'features_snapshot' => ['ai_bot' => true],
            'effective_from' => now()->subMonth(),
            'created_by' => $owner->id,
            'reason' => 'Initial version',
        ]);
        $subscription = BusinessSubscription::create([
            'business_id' => $business->id,
            'plan_id' => $plan->id,
            'plan_version_id' => $version->id,
            'subscription_plan_version_id' => $version->id,
            'billing_anchor_day' => 1,
            'currency' => 'PKR',
            'status' => 'active',
            'current_period_start' => now()->subDays(10),
            'current_period_end' => now()->addDays(20),
            'current_guard' => 'current',
        ]);
        $invoice = SubscriptionInvoice::create([
            'business_id' => $business->id,
            'subscription_id' => $subscription->id,
            'plan_version_id' => $version->id,
            'invoice_number' => 'INV-RECON-001',
            'period_start' => now()->subDays(10),
            'period_end' => now()->addDays(20),
            'amount_minor' => 500000,
            'final_payable_minor' => 500000,
            'outstanding_minor' => 500000,
            'currency' => 'PKR',
            'invoice_status' => 'finalized',
            'collection_status' => 'issued',
            'issued_at' => now()->subHours(2),
            'due_at' => now()->addDays(7),
            'finalized_at' => now()->subHours(2),
            'plan_snapshot' => ['plan_id' => $plan->id, 'version_id' => $version->id],
            'receiving_accounts_snapshot' => [],
        ]);

        // Verify that initially 0 outbox records exist
        $this->assertEquals(0, BillingNotificationOutbox::where('entity_id', $statement->id)->count());
        $this->assertEquals(0, BillingNotificationOutbox::where('entity_id', $invoice->id)->count());

        // 3. Run Reconciliation Service
        $reconciler = app(\App\Domain\Billing\Services\BillingNotificationReconciliationService::class);
        $stats = $reconciler->reconcileRecent(24);

        $this->assertGreaterThanOrEqual(1, $stats['statements']);
        $this->assertGreaterThanOrEqual(1, $stats['invoices']);

        // Verify outbox records were safely generated
        $this->assertGreaterThan(0, BillingNotificationOutbox::where('entity_id', $statement->id)->count());
        $this->assertGreaterThan(0, BillingNotificationOutbox::where('entity_id', $invoice->id)->count());

        // Verify financial ledgers remain 100% intact and untouched
        $this->assertEquals(150000, $statement->fresh()->outstanding_minor);
        $this->assertEquals(500000, $invoice->fresh()->outstanding_minor);

        // 4. Verify Idempotency: re-running reconciliation does not create duplicates
        $secondStats = $reconciler->reconcileRecent(24);
        $this->assertEquals(0, $secondStats['statements']);
        $this->assertEquals(0, $secondStats['invoices']);
    }

    public function test_reconciliation_artisan_command_runs_successfully(): void
    {
        $exitCode = Artisan::call('billing:reconcile-notification-outbox', ['--hours' => 24]);

        $this->assertEquals(0, $exitCode);
        $output = Artisan::output();
        $this->assertStringContainsString('Billing notification reconciliation completed:', $output);
        $this->assertStringContainsString('statements=', $output);
        $this->assertStringContainsString('invoices=', $output);
    }

    /*
    |--------------------------------------------------------------------------
    | WORKER CRASH & STALE PROCESSING RECOVERY
    |--------------------------------------------------------------------------
    */

    public function test_crashed_worker_stale_processing_recovery(): void
    {
        [$business, $owner] = $this->createBusinessWithOwner();

        // Create an item abandoned in 'processing' by a crashed worker 20 minutes ago
        $abandoned = BillingNotificationOutbox::create([
            'business_id' => $business->id,
            'billing_model' => 'pay_per_order',
            'event_type' => 'ppo.payment.submitted',
            'entity_type' => 'payment',
            'entity_id' => (string) Str::uuid(),
            'channel' => 'email',
            'recipient_type' => 'owner',
            'recipient_address' => $owner->email,
            'dedupe_key' => 'stale-processing-'.uniqid(),
            'title' => 'Payment submitted',
            'payload' => ['amount_minor' => 10000],
            'status' => BillingNotificationOutbox::STATUS_PROCESSING,
            'attempts' => 1,
            'max_attempts' => 3,
            'last_attempt_at' => now()->subMinutes(20),
        ]);

        $dispatcher = app(BillingNotificationOutboxDispatcherService::class);

        // Dispatcher must detect stale processing item, reclaim it under lock, and process it
        $stats = $dispatcher->processPending();

        $this->assertEquals(1, $stats['processed']);

        $fresh = $abandoned->fresh();
        $this->assertEquals(2, $fresh->attempts);
        // Under Null transport, it is safely transitioned to suppressed with CHANNEL_DISABLED
        $this->assertEquals(BillingNotificationOutbox::STATUS_SUPPRESSED, $fresh->status);
    }

    /*
    |--------------------------------------------------------------------------
    | DISTINCT REMINDER STAGES AND BILLING PERIOD DEDUPLICATION
    |--------------------------------------------------------------------------
    */

    public function test_reminder_deduplication_allows_distinct_stages_and_periods(): void
    {
        [$business, $owner] = $this->createBusinessWithOwner();

        $statementWeek1 = BusinessBillingStatement::create([
            'business_id' => $business->id,
            'statement_number' => 'STMT-W1',
            'period_start' => now()->subDays(14),
            'period_end' => now()->subDays(7),
            'statement_status' => BusinessBillingStatement::STATUS_FINALIZED,
            'currency' => 'PKR',
            'gross_fee_minor' => 50000,
            'final_payable_minor' => 50000,
            'outstanding_minor' => 50000,
            'due_at' => now()->subDays(1),
        ]);

        $statementWeek2 = BusinessBillingStatement::create([
            'business_id' => $business->id,
            'statement_number' => 'STMT-W2',
            'period_start' => now()->subDays(7),
            'period_end' => now(),
            'statement_status' => BusinessBillingStatement::STATUS_FINALIZED,
            'currency' => 'PKR',
            'gross_fee_minor' => 60000,
            'final_payable_minor' => 60000,
            'outstanding_minor' => 60000,
            'due_at' => now()->addDays(7),
        ]);

        $outboxService = app(BillingNotificationOutboxService::class);

        // 1. Due reminder for Week 1
        $dueEvent = new PpoStatementDueEvent($statementWeek1, 'due');
        $dueRecords = $outboxService->enqueue($dueEvent);
        $this->assertNotEmpty($dueRecords);

        // 2. Overdue Day 3 for Week 1 (MUST NOT collide with due reminder)
        $overdue3Event = new PpoStatementOverdueEvent($statementWeek1, 'overdue_3');
        $overdue3Records = $outboxService->enqueue($overdue3Event);
        $this->assertNotEmpty($overdue3Records);
        $this->assertNotEquals($dueRecords[0]->dedupe_key, $overdue3Records[0]->dedupe_key);

        // 3. Overdue Day 7 for Week 1 (MUST NOT collide with Day 3)
        $overdue7Event = new PpoStatementOverdueEvent($statementWeek1, 'overdue_7');
        $overdue7Records = $outboxService->enqueue($overdue7Event);
        $this->assertNotEmpty($overdue7Records);
        $this->assertNotEquals($overdue3Records[0]->dedupe_key, $overdue7Records[0]->dedupe_key);

        // 4. Week 2 Bill Ready (consecutive billing period - MUST NOT collide)
        $week2Event = new PpoStatementBillReadyEvent($statementWeek2);
        $week2Records = $outboxService->enqueue($week2Event);
        $this->assertNotEmpty($week2Records);
        $this->assertNotEquals($dueRecords[0]->dedupe_key, $week2Records[0]->dedupe_key);

        // 5. Replay of overdue Day 3 on Week 1 (MUST be deduplicated, 0 new rows)
        $initialTotal = BillingNotificationOutbox::count();
        $replayRecords = $outboxService->enqueue($overdue3Event);
        $this->assertEquals($initialTotal, BillingNotificationOutbox::count());
    }

    /*
    |--------------------------------------------------------------------------
    | RECIPIENT & CONSENT SAFETY TESTS
    |--------------------------------------------------------------------------
    */

    public function test_recipient_and_consent_safety_rejects_customer_contacts_and_suppresses_invalid_recipients(): void
    {
        [$business, $owner] = $this->createBusinessWithOwner();

        // 1. Attempt to target a customer contact for commercial collection
        $customerOutbox = BillingNotificationOutbox::create([
            'business_id' => $business->id,
            'billing_model' => 'pay_per_order',
            'event_type' => 'ppo.statement.overdue_3',
            'entity_type' => 'statement',
            'entity_id' => (string) Str::uuid(),
            'channel' => 'whatsapp',
            'recipient_type' => 'customer', // Customer contact attempted!
            'recipient_address' => '+923009999999',
            'dedupe_key' => 'cust-safety-'.uniqid(),
            'title' => 'Overdue Bill',
            'payload' => ['outstanding_minor' => 10000],
            'status' => BillingNotificationOutbox::STATUS_QUEUED,
        ]);

        $guard = app(\App\Domain\Billing\Services\BillingNotificationPreflightGuard::class);
        $decision = $guard->shouldDispatch($customerOutbox);

        $this->assertFalse($decision['dispatch']);
        $this->assertEquals('INVALID_RECIPIENT_TYPE', $decision['reason']);

        // 2. Outbox item with invalid email format
        $invalidEmailOutbox = BillingNotificationOutbox::create([
            'business_id' => $business->id,
            'billing_model' => 'pay_per_order',
            'event_type' => 'ppo.statement.due',
            'entity_type' => 'statement',
            'entity_id' => (string) Str::uuid(),
            'channel' => 'email',
            'recipient_type' => 'owner',
            'recipient_address' => 'not-an-email',
            'dedupe_key' => 'email-safety-'.uniqid(),
            'title' => 'Due Bill',
            'payload' => ['outstanding_minor' => 10000],
            'status' => BillingNotificationOutbox::STATUS_QUEUED,
        ]);

        $emailDecision = $guard->shouldDispatch($invalidEmailOutbox);
        $this->assertFalse($emailDecision['dispatch']);
        $this->assertEquals('INVALID_EMAIL_RECIPIENT', $emailDecision['reason']);
    }
}
