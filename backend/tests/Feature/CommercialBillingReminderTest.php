<?php

namespace Tests\Feature;

use App\Domain\CommercialBilling\CommercialBillingReminderService;
use App\Domain\CommercialBilling\CommercialOrderBillingService;
use App\Domain\CommercialBilling\CommercialPlatformPolicyService;
use App\Domain\CommercialBilling\CommercialPricingVersionService;
use App\Domain\CommercialBilling\CommercialStatementService;
use App\Models\Business;
use App\Models\BusinessBillingStatement;
use App\Models\BusinessMember;
use App\Models\CommercialBillingReminderEvent;
use App\Models\CommercialPayment;
use App\Models\CommercialPaymentAllocation;
use App\Models\CommercialPlatformPolicyAudit;
use App\Models\Customer;
use App\Models\RestaurantOrder;
use App\Models\RestaurantOrderItem;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class CommercialBillingReminderTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /*
    |--------------------------------------------------------------------------
    | POLICY TESTS
    |--------------------------------------------------------------------------
    */

    public function test_default_reminders_enabled_and_fixed_cadence_exposed(): void
    {
        $admin = User::factory()->create(['is_superadmin' => true]);

        $response = $this->actingAs($admin)
            ->getJson('/api/v1/superadmin/commercial-billing/setup/policy')
            ->assertOk();

        $response->assertJsonPath('data.automatic_reminders.enabled', true);
        $response->assertJsonPath('data.automatic_reminders.schedule.bill_ready', 'immediate');
        $response->assertJsonPath('data.automatic_reminders.schedule.pre_due_days', 2);
        $response->assertJsonPath('data.automatic_reminders.schedule.due_date', true);
        $response->assertJsonPath('data.automatic_reminders.schedule.overdue_days', [3, 7]);
        $response->assertJsonPath('data.automatic_reminders.editable_schedule', false);
    }

    public function test_superadmin_can_toggle_reminders_with_audit(): void
    {
        $admin = User::factory()->create(['is_superadmin' => true]);

        // Disable reminders
        $resDisable = $this->actingAs($admin)
            ->patchJson('/api/v1/superadmin/commercial-billing/setup/policy', [
                'reason' => 'Temporarily pausing automated reminders for system review',
                'reminders_enabled' => false,
            ])
            ->assertOk();

        $resDisable->assertJsonPath('data.automatic_reminders.enabled', false);

        $auditDisable = CommercialPlatformPolicyAudit::query()->latest('created_at')->first();
        $this->assertNotNull($auditDisable);
        $this->assertSame('policy_updated', $auditDisable->action);
        $this->assertSame('Temporarily pausing automated reminders for system review', $auditDisable->reason);
        $this->assertTrue($auditDisable->old_values['reminders_enabled']);
        $this->assertFalse($auditDisable->new_values['reminders_enabled']);

        // Re-enable reminders
        $resEnable = $this->actingAs($admin)
            ->patchJson('/api/v1/superadmin/commercial-billing/setup/policy', [
                'reason' => 'Re-enabling reminders after maintenance',
                'reminders_enabled' => true,
            ])
            ->assertOk();

        $resEnable->assertJsonPath('data.automatic_reminders.enabled', true);
    }

    public function test_cadence_fields_are_immutable_and_return_422(): void
    {
        $admin = User::factory()->create(['is_superadmin' => true]);

        $this->actingAs($admin)
            ->patchJson('/api/v1/superadmin/commercial-billing/setup/policy', [
                'reason' => 'Attempting to edit cadence',
                'pre_due_days' => 3,
            ])
            ->assertStatus(422)
            ->assertJsonPath('message', "Field 'pre_due_days' is a read-only V1 policy invariant and cannot be modified.");

        $this->actingAs($admin)
            ->patchJson('/api/v1/superadmin/commercial-billing/setup/policy', [
                'reason' => 'Attempting to edit overdue cadence',
                'overdue_days' => [5, 10],
            ])
            ->assertStatus(422)
            ->assertJsonPath('message', "Field 'overdue_days' is a read-only V1 policy invariant and cannot be modified.");
    }

    /*
    |--------------------------------------------------------------------------
    | BILL READY TESTS
    |--------------------------------------------------------------------------
    */

    public function test_finalizing_with_reminders_enabled_creates_exactly_one_bill_ready_event(): void
    {
        $business = $this->createBusiness('Asia/Karachi');
        $statement = $this->createFinalizedStatement($business, 15000, Carbon::parse('2026-10-10 12:00:00 UTC'));

        $event = CommercialBillingReminderEvent::query()
            ->where('business_billing_statement_id', $statement->id)
            ->where('event_type', CommercialBillingReminderEvent::EVENT_BILL_READY)
            ->sole();

        $this->assertSame($business->id, $event->business_id);
        $this->assertSame($statement->final_payable_minor, $event->amount_due_minor);
        $this->assertSame('PKR', $event->currency);
        $this->assertSame('none', $event->payment_coverage_state);
        $this->assertSame(0, $event->pending_payment_minor);
        $this->assertStringContainsString($statement->statement_number, $event->message);
    }

    public function test_repeated_finalize_does_not_duplicate_bill_ready_event(): void
    {
        $business = $this->createBusiness('Asia/Karachi');
        $statement = $this->createFinalizedStatement($business, 15000, Carbon::parse('2026-10-10 12:00:00 UTC'));

        // Repeated finalize call
        $statementService = app(CommercialStatementService::class);
        $statementService->finalize($statement);

        $count = CommercialBillingReminderEvent::query()
            ->where('business_billing_statement_id', $statement->id)
            ->where('event_type', CommercialBillingReminderEvent::EVENT_BILL_READY)
            ->count();

        $this->assertSame(1, $count);
    }

    public function test_finalizing_with_reminders_disabled_creates_no_bill_ready_event(): void
    {
        $admin = User::factory()->create(['is_superadmin' => true]);
        app(CommercialPlatformPolicyService::class)->updatePolicy(['reminders_enabled' => false], 'Test pause', (string) $admin->id);

        $business = $this->createBusiness('Asia/Karachi');
        $statement = $this->createFinalizedStatement($business, 15000, Carbon::parse('2026-10-10 12:00:00 UTC'));

        $this->assertFalse(CommercialBillingReminderEvent::query()
            ->where('business_billing_statement_id', $statement->id)
            ->where('event_type', CommercialBillingReminderEvent::EVENT_BILL_READY)
            ->exists());
    }

    public function test_re_enabling_reminders_does_not_retroactively_create_bill_ready_event(): void
    {
        $admin = User::factory()->create(['is_superadmin' => true]);
        $policyService = app(CommercialPlatformPolicyService::class);
        $policyService->updatePolicy(['reminders_enabled' => false], 'Test pause', (string) $admin->id);

        $business = $this->createBusiness('Asia/Karachi');
        $statement = $this->createFinalizedStatement($business, 15000, Carbon::parse('2026-10-10 12:00:00 UTC'));

        // Re-enable reminders
        $policyService->updatePolicy(['reminders_enabled' => true], 'Re-enabled', (string) $admin->id);

        // Process scheduled reminders
        Artisan::call('commercial:process-billing-reminders', ['--business' => $business->id]);

        $this->assertFalse(CommercialBillingReminderEvent::query()
            ->where('business_billing_statement_id', $statement->id)
            ->where('event_type', CommercialBillingReminderEvent::EVENT_BILL_READY)
            ->exists());
    }

    /*
    |--------------------------------------------------------------------------
    | DATE STAGE TESTS
    |--------------------------------------------------------------------------
    */

    public function test_pre_due_created_two_days_before_due_date(): void
    {
        // Due date: 2026-10-15 12:00:00 UTC -> 2026-10-15 Asia/Karachi
        $dueDate = Carbon::parse('2026-10-15 12:00:00 UTC');
        $business = $this->createBusiness('Asia/Karachi');
        $statement = $this->createManualFinalizedStatement($business, 20000, $dueDate);

        // Test at Day -3: should NOT create reminder
        Carbon::setTestNow(Carbon::parse('2026-10-12 12:00:00 Asia/Karachi'));
        Artisan::call('commercial:process-billing-reminders', ['--business' => $business->id]);
        $this->assertFalse(CommercialBillingReminderEvent::where('business_billing_statement_id', $statement->id)->where('event_type', 'pre_due')->exists());

        // Test at Day -2: creates pre_due
        Carbon::setTestNow(Carbon::parse('2026-10-13 12:00:00 Asia/Karachi'));
        Artisan::call('commercial:process-billing-reminders', ['--business' => $business->id]);
        $this->assertTrue(CommercialBillingReminderEvent::where('business_billing_statement_id', $statement->id)->where('event_type', 'pre_due')->exists());

        // Test at Day -1: does not create duplicates or new stage
        Carbon::setTestNow(Carbon::parse('2026-10-14 12:00:00 Asia/Karachi'));
        Artisan::call('commercial:process-billing-reminders', ['--business' => $business->id]);
        $this->assertSame(1, CommercialBillingReminderEvent::where('business_billing_statement_id', $statement->id)->count());
    }

    public function test_due_created_on_due_date(): void
    {
        $dueDate = Carbon::parse('2026-10-15 12:00:00 UTC');
        $business = $this->createBusiness('Asia/Karachi');
        $statement = $this->createManualFinalizedStatement($business, 20000, $dueDate);

        Carbon::setTestNow(Carbon::parse('2026-10-15 14:00:00 Asia/Karachi'));
        Artisan::call('commercial:process-billing-reminders', ['--business' => $business->id]);

        $dueEvent = CommercialBillingReminderEvent::where('business_billing_statement_id', $statement->id)
            ->where('event_type', CommercialBillingReminderEvent::EVENT_DUE)
            ->first();

        $this->assertNotNull($dueEvent);
        $this->assertSame('Your weekly OrderPilot bill is due today.', $dueEvent->title);
    }

    public function test_overdue_3_created_on_day_plus_3(): void
    {
        $dueDate = Carbon::parse('2026-10-15 12:00:00 UTC');
        $business = $this->createBusiness('Asia/Karachi');
        $statement = $this->createManualFinalizedStatement($business, 20000, $dueDate);

        // Day +1 & +2: no overdue_3
        Carbon::setTestNow(Carbon::parse('2026-10-16 12:00:00 Asia/Karachi'));
        Artisan::call('commercial:process-billing-reminders', ['--business' => $business->id]);
        $this->assertFalse(CommercialBillingReminderEvent::where('business_billing_statement_id', $statement->id)->where('event_type', 'overdue_3')->exists());

        Carbon::setTestNow(Carbon::parse('2026-10-17 12:00:00 Asia/Karachi'));
        Artisan::call('commercial:process-billing-reminders', ['--business' => $business->id]);
        $this->assertFalse(CommercialBillingReminderEvent::where('business_billing_statement_id', $statement->id)->where('event_type', 'overdue_3')->exists());

        // Day +3: overdue_3 created
        Carbon::setTestNow(Carbon::parse('2026-10-18 12:00:00 Asia/Karachi'));
        Artisan::call('commercial:process-billing-reminders', ['--business' => $business->id]);
        $this->assertTrue(CommercialBillingReminderEvent::where('business_billing_statement_id', $statement->id)->where('event_type', 'overdue_3')->exists());
    }

    public function test_overdue_7_created_on_day_plus_7(): void
    {
        $dueDate = Carbon::parse('2026-10-15 12:00:00 UTC');
        $business = $this->createBusiness('Asia/Karachi');
        $statement = $this->createManualFinalizedStatement($business, 20000, $dueDate);

        // Day +7: overdue_7 created
        Carbon::setTestNow(Carbon::parse('2026-10-22 12:00:00 Asia/Karachi'));
        Artisan::call('commercial:process-billing-reminders', ['--business' => $business->id]);
        $this->assertTrue(CommercialBillingReminderEvent::where('business_billing_statement_id', $statement->id)->where('event_type', 'overdue_7')->exists());
    }

    public function test_missed_run_on_day_plus_8_creates_overdue_7_only_without_backfilling_earlier_stages(): void
    {
        $dueDate = Carbon::parse('2026-10-15 12:00:00 UTC');
        $business = $this->createBusiness('Asia/Karachi');
        $statement = $this->createManualFinalizedStatement($business, 20000, $dueDate);

        // Scheduler offline until Day +8:
        Carbon::setTestNow(Carbon::parse('2026-10-23 12:00:00 Asia/Karachi'));
        Artisan::call('commercial:process-billing-reminders', ['--business' => $business->id]);

        $events = CommercialBillingReminderEvent::where('business_billing_statement_id', $statement->id)->get();
        $this->assertCount(1, $events);
        $this->assertSame(CommercialBillingReminderEvent::EVENT_OVERDUE_7, $events->first()->event_type);
    }

    public function test_business_timezone_boundaries_are_respected(): void
    {
        // Due date: 2026-10-15 00:00:00 UTC
        $dueDate = Carbon::parse('2026-10-15 00:00:00 UTC');
        // Business in New York (EDT, UTC-4)
        $nyBiz = $this->createBusiness('America/New_York');
        $statement = $this->createManualFinalizedStatement($nyBiz, 25000, $dueDate);

        // Server time: 2026-10-14 22:00:00 UTC.
        // In UTC, it's Oct 14. In NY, it's 2026-10-14 18:00:00 (Day -1).
        // Due date converted to NY is 2026-10-14 20:00:00 (Day 0 starts on Oct 14 in NY).
        // Let's set exact local dates to verify:
        // Local NY due date = 2026-10-15 in America/New_York
        $nyDueDate = Carbon::parse('2026-10-15 12:00:00 America/New_York')->setTimezone('UTC');
        $statement->update(['due_at' => $nyDueDate]);

        // When NY local time is Oct 14 23:00 (server UTC Oct 15 03:00), NY has NOT reached Oct 15 yet
        Carbon::setTestNow(Carbon::parse('2026-10-14 23:00:00 America/New_York'));
        Artisan::call('commercial:process-billing-reminders', ['--business' => $nyBiz->id]);
        $this->assertFalse(CommercialBillingReminderEvent::where('business_billing_statement_id', $statement->id)->where('event_type', 'due')->exists());

        // When NY local time reaches Oct 15 00:05:
        Carbon::setTestNow(Carbon::parse('2026-10-15 00:05:00 America/New_York'));
        Artisan::call('commercial:process-billing-reminders', ['--business' => $nyBiz->id]);
        $this->assertTrue(CommercialBillingReminderEvent::where('business_billing_statement_id', $statement->id)->where('event_type', 'due')->exists());
    }

    /*
    |--------------------------------------------------------------------------
    | SETTLEMENT TESTS
    |--------------------------------------------------------------------------
    */

    public function test_fully_paid_statement_generates_no_future_reminders(): void
    {
        $dueDate = Carbon::parse('2026-10-15 12:00:00 UTC');
        $business = $this->createBusiness('Asia/Karachi');
        $statement = $this->createManualFinalizedStatement($business, 20000, $dueDate);

        // Mark paid (outstanding = 0)
        $statement->update(['outstanding_minor' => 0, 'collection_status' => BusinessBillingStatement::COLLECTION_PAID]);

        Carbon::setTestNow(Carbon::parse('2026-10-15 12:00:00 Asia/Karachi'));
        Artisan::call('commercial:process-billing-reminders', ['--business' => $business->id]);

        $this->assertSame(0, CommercialBillingReminderEvent::where('business_billing_statement_id', $statement->id)->count());
    }

    public function test_reversal_restoring_outstanding_allows_next_current_stage(): void
    {
        $dueDate = Carbon::parse('2026-10-15 12:00:00 UTC');
        $business = $this->createBusiness('Asia/Karachi');
        $statement = $this->createManualFinalizedStatement($business, 20000, $dueDate);

        // On Due Date (Day 0), due reminder is created
        Carbon::setTestNow(Carbon::parse('2026-10-15 12:00:00 Asia/Karachi'));
        Artisan::call('commercial:process-billing-reminders', ['--business' => $business->id]);
        $this->assertTrue(CommercialBillingReminderEvent::where('business_billing_statement_id', $statement->id)->where('event_type', 'due')->exists());

        // On Day +2, statement is settled
        $statement->update(['outstanding_minor' => 0, 'collection_status' => BusinessBillingStatement::COLLECTION_PAID]);

        // On Day +3, scheduler runs, but statement is paid -> no overdue_3 created
        Carbon::setTestNow(Carbon::parse('2026-10-18 12:00:00 Asia/Karachi'));
        Artisan::call('commercial:process-billing-reminders', ['--business' => $business->id]);
        $this->assertFalse(CommercialBillingReminderEvent::where('business_billing_statement_id', $statement->id)->where('event_type', 'overdue_3')->exists());

        // On Day +5, payment reversed! Outstanding restored
        $statement->update(['outstanding_minor' => 20000, 'collection_status' => BusinessBillingStatement::COLLECTION_UNPAID]);

        // Next run on Day +5 evaluates current date -> creates overdue_3
        Carbon::setTestNow(Carbon::parse('2026-10-20 12:00:00 Asia/Karachi'));
        Artisan::call('commercial:process-billing-reminders', ['--business' => $business->id]);
        $this->assertTrue(CommercialBillingReminderEvent::where('business_billing_statement_id', $statement->id)->where('event_type', 'overdue_3')->exists());
    }

    /*
    |--------------------------------------------------------------------------
    | PENDING PAYMENT COVERAGE TESTS
    |--------------------------------------------------------------------------
    */

    public function test_no_pending_payment_creates_standard_reminder(): void
    {
        $dueDate = Carbon::parse('2026-10-15 12:00:00 UTC');
        $business = $this->createBusiness('Asia/Karachi');
        $statement = $this->createManualFinalizedStatement($business, 30000, $dueDate);

        Carbon::setTestNow(Carbon::parse('2026-10-15 12:00:00 Asia/Karachi'));
        Artisan::call('commercial:process-billing-reminders', ['--business' => $business->id]);

        $event = CommercialBillingReminderEvent::where('business_billing_statement_id', $statement->id)
            ->where('event_type', 'due')
            ->sole();

        $this->assertSame('none', $event->payment_coverage_state);
        $this->assertSame(0, $event->pending_payment_minor);
        $this->assertStringNotContainsString('submitted for verification', $event->message);
    }

    public function test_partial_pending_payment_creates_reminder_with_partial_context_without_reducing_accounting_due(): void
    {
        $dueDate = Carbon::parse('2026-10-15 12:00:00 UTC');
        $business = $this->createBusiness('Asia/Karachi');
        $statement = $this->createManualFinalizedStatement($business, 30000, $dueDate);

        // Submit pending payment of 10000 (less than 30000)
        $this->createPendingPayment($business, 10000, 'PKR');

        Carbon::setTestNow(Carbon::parse('2026-10-15 12:00:00 Asia/Karachi'));
        Artisan::call('commercial:process-billing-reminders', ['--business' => $business->id]);

        $event = CommercialBillingReminderEvent::where('business_billing_statement_id', $statement->id)
            ->where('event_type', 'due')
            ->sole();

        $this->assertSame('partial', $event->payment_coverage_state);
        $this->assertSame(10000, $event->pending_payment_minor);
        $this->assertSame(30000, $event->amount_due_minor); // Accounting outstanding untouched
        $this->assertStringContainsString('submitted for verification', $event->message);
        $this->assertStringContainsString('remains due until verified', $event->message);
        $this->assertStringContainsString('Further action may still be required', $event->message);

        // Statement accounting fields are NOT mutated
        $statement->refresh();
        $this->assertSame(30000, $statement->outstanding_minor);
        $this->assertSame(0, $statement->settled_minor);
    }

    public function test_full_pending_payment_coverage_suppresses_aggressive_unpaid_reminders(): void
    {
        $dueDate = Carbon::parse('2026-10-15 12:00:00 UTC');
        $business = $this->createBusiness('Asia/Karachi');
        $statement = $this->createManualFinalizedStatement($business, 30000, $dueDate);

        // Submit pending payment of 30000 (equal to 30000 outstanding)
        $this->createPendingPayment($business, 30000, 'PKR');

        Carbon::setTestNow(Carbon::parse('2026-10-15 12:00:00 Asia/Karachi'));
        Artisan::call('commercial:process-billing-reminders', ['--business' => $business->id]);

        // Unpaid due reminder is suppressed!
        $this->assertFalse(CommercialBillingReminderEvent::where('business_billing_statement_id', $statement->id)->where('event_type', 'due')->exists());

        // Dashboard reports awaiting verification
        $reminderService = app(CommercialBillingReminderService::class);
        $state = $reminderService->getDashboardReminderState($business);
        $this->assertSame('payment_awaiting_verification', $state['state']);
    }

    public function test_pending_payment_rejection_resumes_only_highest_current_applicable_stage(): void
    {
        $dueDate = Carbon::parse('2026-10-15 12:00:00 UTC');
        $business = $this->createBusiness('Asia/Karachi');
        $statement = $this->createManualFinalizedStatement($business, 30000, $dueDate);

        $payment = $this->createPendingPayment($business, 30000, 'PKR');

        // Due date (Day 0): full pending coverage suppresses due reminder
        Carbon::setTestNow(Carbon::parse('2026-10-15 12:00:00 Asia/Karachi'));
        Artisan::call('commercial:process-billing-reminders', ['--business' => $business->id]);
        $this->assertSame(0, CommercialBillingReminderEvent::where('business_billing_statement_id', $statement->id)->count());

        // On Day +4, SuperAdmin rejects the payment
        Carbon::setTestNow(Carbon::parse('2026-10-19 12:00:00 Asia/Karachi'));
        $payment->update([
            'status' => CommercialPayment::STATUS_REJECTED,
            'rejected_at' => now(),
            'rejection_reason' => 'Invalid transaction slip',
        ]);

        // Next reminder run on Day +4: creates overdue_3 only, NOT pre_due + due burst
        Artisan::call('commercial:process-billing-reminders', ['--business' => $business->id]);

        $events = CommercialBillingReminderEvent::where('business_billing_statement_id', $statement->id)->get();
        $this->assertCount(1, $events);
        $this->assertSame(CommercialBillingReminderEvent::EVENT_OVERDUE_3, $events->first()->event_type);
    }

    public function test_full_pending_payment_in_different_currency_does_not_suppress_reminders(): void
    {
        $dueDate = Carbon::parse('2026-10-15 12:00:00 UTC');
        $business = $this->createBusiness('Asia/Karachi', 'PKR');
        $statement = $this->createManualFinalizedStatement($business, 30000, $dueDate, 'PKR');

        // Submit pending payment in USD instead of PKR
        $this->createPendingPayment($business, 50000, 'USD');

        Carbon::setTestNow(Carbon::parse('2026-10-15 12:00:00 Asia/Karachi'));
        Artisan::call('commercial:process-billing-reminders', ['--business' => $business->id]);

        // Due reminder is NOT suppressed for PKR statement
        $event = CommercialBillingReminderEvent::where('business_billing_statement_id', $statement->id)
            ->where('event_type', 'due')
            ->first();

        $this->assertNotNull($event);
        $this->assertSame('none', $event->payment_coverage_state);
    }

    /*
    |--------------------------------------------------------------------------
    | IDEMPOTENCY & CONCURRENCY TESTS
    |--------------------------------------------------------------------------
    */

    public function test_repeated_command_execution_does_not_duplicate_reminders(): void
    {
        $dueDate = Carbon::parse('2026-10-15 12:00:00 UTC');
        $business = $this->createBusiness('Asia/Karachi');
        $statement = $this->createManualFinalizedStatement($business, 20000, $dueDate);

        Carbon::setTestNow(Carbon::parse('2026-10-15 12:00:00 Asia/Karachi'));
        Artisan::call('commercial:process-billing-reminders', ['--business' => $business->id]);
        Artisan::call('commercial:process-billing-reminders', ['--business' => $business->id]);
        Artisan::call('commercial:process-billing-reminders', ['--business' => $business->id]);

        $this->assertSame(1, CommercialBillingReminderEvent::where('business_billing_statement_id', $statement->id)->count());
    }

    public function test_simulated_unique_race_is_handled_gracefully(): void
    {
        $dueDate = Carbon::parse('2026-10-15 12:00:00 UTC');
        $business = $this->createBusiness('Asia/Karachi');
        $statement = $this->createManualFinalizedStatement($business, 20000, $dueDate);

        $reminderService = app(CommercialBillingReminderService::class);

        // First creation
        $event1 = $reminderService->createReminderEvent(
            businessId: $business->id,
            statementId: $statement->id,
            statementNumber: $statement->statement_number,
            eventType: 'due',
            currency: 'PKR',
            amountDueMinor: 20000,
            dueAt: $dueDate,
            coverageState: 'none'
        );

        // Second creation with exact same statement + event_type
        $event2 = $reminderService->createReminderEvent(
            businessId: $business->id,
            statementId: $statement->id,
            statementNumber: $statement->statement_number,
            eventType: 'due',
            currency: 'PKR',
            amountDueMinor: 20000,
            dueAt: $dueDate,
            coverageState: 'none'
        );

        $this->assertNotNull($event1);
        $this->assertNotNull($event2);
        $this->assertSame($event1->id, $event2->id);
    }

    public function test_conflict_safe_idempotent_creation_inside_active_db_transaction(): void
    {
        $dueDate = Carbon::parse('2026-10-15 12:00:00 UTC');
        $business = $this->createBusiness('Asia/Karachi');
        $statement = $this->createManualFinalizedStatement($business, 20000, $dueDate);
        $reminderService = app(CommercialBillingReminderService::class);

        // Execute inside an active DB transaction to prove transaction is never aborted
        $result = DB::transaction(function () use ($reminderService, $business, $statement, $dueDate) {
            $event1 = $reminderService->createReminderEvent(
                businessId: $business->id,
                statementId: $statement->id,
                statementNumber: $statement->statement_number,
                eventType: 'due',
                currency: 'PKR',
                amountDueMinor: 20000,
                dueAt: $dueDate,
                coverageState: 'none'
            );

            // Re-attempt exact same creation inside same transaction
            $event2 = $reminderService->createReminderEvent(
                businessId: $business->id,
                statementId: $statement->id,
                statementNumber: $statement->statement_number,
                eventType: 'due',
                currency: 'PKR',
                amountDueMinor: 20000,
                dueAt: $dueDate,
                coverageState: 'none'
            );

            // Subsequent query must succeed (not aborted)
            $count = CommercialBillingReminderEvent::query()
                ->where('business_billing_statement_id', $statement->id)
                ->where('event_type', 'due')
                ->count();

            return [$event1, $event2, $count];
        });

        $this->assertNotNull($result[0]);
        $this->assertNotNull($result[1]);
        $this->assertSame($result[0]->id, $result[1]->id);
        $this->assertSame(1, $result[2]);
    }

    public function test_verified_partial_payment_reduces_reminder_amount_due_minor_to_current_outstanding(): void
    {
        $dueDate = Carbon::parse('2026-10-15 12:00:00 UTC');
        $business = $this->createBusiness('Asia/Karachi');
        $statement = $this->createManualFinalizedStatement($business, 10000, $dueDate);

        // 1. Bill ready amount snapshot is 10,000 (original payable at issue)
        $reminderService = app(CommercialBillingReminderService::class);
        $billReady = $reminderService->createBillReadyEvent($statement);
        $this->assertNotNull($billReady);
        $this->assertSame(10000, $billReady->amount_due_minor);

        // 2. Legitimate verified payment allocation of 4,000
        $payment = CommercialPayment::create([
            'business_id' => $business->id,
            'amount_minor' => 4000,
            'currency' => 'PKR',
            'payment_method' => 'bank_transfer',
            'status' => CommercialPayment::STATUS_VERIFIED,
            'submitted_at' => now(),
            'submitted_by_type' => 'user',
            'submitted_by_id' => (string) User::factory()->create()->id,
            'verified_at' => now(),
            'verified_by_type' => 'user',
            'verified_by_id' => (string) User::factory()->create()->id,
        ]);
        CommercialPaymentAllocation::create([
            'commercial_payment_id' => $payment->id,
            'business_billing_statement_id' => $statement->id,
            'business_id' => $business->id,
            'amount_minor' => 4000,
        ]);
        $statement->update([
            'settled_minor' => 4000,
            'outstanding_minor' => 6000,
            'collection_status' => BusinessBillingStatement::COLLECTION_PARTIAL,
        ]);

        // 3. Also add an unverified pending payment of 1,000
        $this->createPendingPayment($business, 1000, 'PKR');

        // 4. Move clock to eligible overdue stage (Day +3)
        Carbon::setTestNow(Carbon::parse('2026-10-18 12:00:00 Asia/Karachi'));
        Artisan::call('commercial:process-billing-reminders', ['--business' => $business->id]);

        // 5. Overdue reminder amount_due_minor MUST be current outstanding (6,000), NOT 10,000 and NOT reduced by pending 1,000!
        $overdueEvent = CommercialBillingReminderEvent::where('business_billing_statement_id', $statement->id)
            ->where('event_type', CommercialBillingReminderEvent::EVENT_OVERDUE_3)
            ->sole();

        $this->assertSame(6000, $overdueEvent->amount_due_minor);
        $this->assertSame('partial', $overdueEvent->payment_coverage_state);
        $this->assertSame(1000, $overdueEvent->pending_payment_minor);
        $this->assertStringContainsString('60.00', $overdueEvent->message);
        $this->assertStringContainsString('10.00', $overdueEvent->message);

        // Accounting outstanding remains 6,000
        $statement->refresh();
        $this->assertSame(6000, $statement->outstanding_minor);
    }

    public function test_reminder_event_model_is_immutable_against_updates_and_deletes(): void
    {
        $dueDate = Carbon::parse('2026-10-15 12:00:00 UTC');
        $business = $this->createBusiness('Asia/Karachi');
        $statement = $this->createManualFinalizedStatement($business, 10000, $dueDate);

        $event = app(CommercialBillingReminderService::class)->createReminderEvent(
            businessId: $business->id,
            statementId: $statement->id,
            statementNumber: $statement->statement_number,
            eventType: 'bill_ready',
            currency: 'PKR',
            amountDueMinor: 10000,
            dueAt: $dueDate,
            coverageState: 'none'
        );

        $this->assertNotNull($event);
        $originalTitle = $event->title;

        // Update attempt fails with LogicException
        $updateThrew = false;
        try {
            $event->update(['title' => 'Tampered Title']);
        } catch (\LogicException $e) {
            $updateThrew = true;
            $this->assertStringContainsString('COMMERCIAL_REMINDER_EVENT_IMMUTABLE', $e->getMessage());
        }
        $this->assertTrue($updateThrew, 'Updating an immutable reminder event must throw LogicException');

        // Delete attempt fails with LogicException
        $deleteThrew = false;
        try {
            $event->delete();
        } catch (\LogicException $e) {
            $deleteThrew = true;
            $this->assertStringContainsString('COMMERCIAL_REMINDER_EVENT_IMMUTABLE', $e->getMessage());
        }
        $this->assertTrue($deleteThrew, 'Deleting an immutable reminder event must throw LogicException');

        // Ensure database state is completely unchanged
        $fresh = CommercialBillingReminderEvent::query()->find($event->id);
        $this->assertNotNull($fresh);
        $this->assertSame($originalTitle, $fresh->title);
    }

    public function test_business_local_due_date_formatting_for_positive_utc_offset_karachi(): void
    {
        // Local due: 2026-10-12 00:00:00 Asia/Karachi (UTC+5)
        // Equivalent UTC: 2026-10-11 19:00:00 UTC
        $dueUtc = Carbon::parse('2026-10-11 19:00:00 UTC');
        $business = $this->createBusiness('Asia/Karachi');
        $statement = $this->createManualFinalizedStatement($business, 15000, $dueUtc);
        $reminderService = app(CommercialBillingReminderService::class);

        // A. Bill ready message must contain 2026-10-12 and NOT 2026-10-11
        $billReady = $reminderService->createBillReadyEvent($statement);
        $this->assertNotNull($billReady);
        $this->assertStringContainsString('2026-10-12', $billReady->message);
        $this->assertStringNotContainsString('2026-10-11', $billReady->message);

        // B. Due reminder on local due date (2026-10-12 10:00:00 Asia/Karachi)
        Carbon::setTestNow(Carbon::parse('2026-10-12 10:00:00 Asia/Karachi'));
        Artisan::call('commercial:process-billing-reminders', ['--business' => $business->id]);

        $dueEvent = CommercialBillingReminderEvent::where('business_billing_statement_id', $statement->id)
            ->where('event_type', CommercialBillingReminderEvent::EVENT_DUE)
            ->sole();
        $this->assertStringContainsString('2026-10-12', $dueEvent->message);
        $this->assertStringNotContainsString('2026-10-11', $dueEvent->message);

        // C. Overdue reminder on day +3 (2026-10-15 10:00:00 Asia/Karachi)
        Carbon::setTestNow(Carbon::parse('2026-10-15 10:00:00 Asia/Karachi'));
        Artisan::call('commercial:process-billing-reminders', ['--business' => $business->id]);

        $overdueEvent = CommercialBillingReminderEvent::where('business_billing_statement_id', $statement->id)
            ->where('event_type', CommercialBillingReminderEvent::EVENT_OVERDUE_3)
            ->sole();
        $this->assertStringContainsString('2026-10-12', $overdueEvent->message);
        $this->assertStringNotContainsString('2026-10-11', $overdueEvent->message);

        // Stored API due_at remains authoritative ISO UTC timestamp
        $formatted = $reminderService->formatEvent($overdueEvent);
        $this->assertSame($dueUtc->toIso8601String(), $formatted['due_at']);
    }

    public function test_business_local_due_date_formatting_for_negative_utc_offset_new_york(): void
    {
        // Local due: 2026-10-15 22:00:00 America/New_York (UTC-4 in EDT)
        // Equivalent UTC: 2026-10-16 02:00:00 UTC
        $dueUtc = Carbon::parse('2026-10-16 02:00:00 UTC');
        $business = $this->createBusiness('America/New_York');
        $statement = $this->createManualFinalizedStatement($business, 25000, $dueUtc, 'USD');
        $reminderService = app(CommercialBillingReminderService::class);

        // A. Bill ready message must contain local 2026-10-15 and NOT UTC 2026-10-16
        $billReady = $reminderService->createBillReadyEvent($statement);
        $this->assertNotNull($billReady);
        $this->assertStringContainsString('2026-10-15', $billReady->message);
        $this->assertStringNotContainsString('2026-10-16', $billReady->message);

        // B. Due reminder on local due date (2026-10-15 12:00:00 America/New_York)
        Carbon::setTestNow(Carbon::parse('2026-10-15 12:00:00 America/New_York'));
        Artisan::call('commercial:process-billing-reminders', ['--business' => $business->id]);

        $dueEvent = CommercialBillingReminderEvent::where('business_billing_statement_id', $statement->id)
            ->where('event_type', CommercialBillingReminderEvent::EVENT_DUE)
            ->sole();
        $this->assertStringContainsString('2026-10-15', $dueEvent->message);
        $this->assertStringNotContainsString('2026-10-16', $dueEvent->message);
    }

    /*
    |--------------------------------------------------------------------------
    | READ API TESTS
    |--------------------------------------------------------------------------
    */

    public function test_owner_and_manager_can_read_reminders(): void
    {
        [$owner, $business] = $this->businessWithRole('owner');
        $manager = User::factory()->create();
        BusinessMember::create(['business_id' => $business->id, 'user_id' => $manager->id, 'role' => 'manager', 'is_active' => true]);

        $dueDate = Carbon::parse('2026-10-15 12:00:00 UTC');
        $this->createManualFinalizedStatement($business, 18000, $dueDate);

        // Owner read
        $resOwner = $this->actingAs($owner)
            ->withHeader('X-Business-Id', $business->id)
            ->getJson('/api/v1/billing/reminders')
            ->assertOk();

        $resOwner->assertJsonPath('data.state', 'action_required');
        $resOwner->assertJsonPath('data.outstanding.amount_minor', 18000);
        $resOwner->assertJsonPath('data.outstanding.currency', 'PKR');

        // Manager read
        $resManager = $this->actingAs($manager)
            ->withHeader('X-Business-Id', $business->id)
            ->getJson('/api/v1/billing/reminders')
            ->assertOk();

        $resManager->assertJsonPath('data.state', 'action_required');
    }

    public function test_operator_is_denied_access_to_reminders(): void
    {
        [$operator, $business] = $this->businessWithRole('operator');

        $this->actingAs($operator)
            ->withHeader('X-Business-Id', $business->id)
            ->getJson('/api/v1/billing/reminders')
            ->assertForbidden();
    }

    public function test_tenant_isolation_is_enforced_on_reminders(): void
    {
        [$ownerA, $bizA] = $this->businessWithRole('owner');
        [, $bizB] = $this->businessWithRole('owner');

        $this->createManualFinalizedStatement($bizA, 10000, Carbon::now()->addDays(5));
        $this->createManualFinalizedStatement($bizB, 50000, Carbon::now()->addDays(5));

        $resA = $this->actingAs($ownerA)
            ->withHeader('X-Business-Id', $bizA->id)
            ->getJson('/api/v1/billing/reminders')
            ->assertOk();

        // Must see only BizA outstanding (10000), not BizB (50000)
        $resA->assertJsonPath('data.outstanding.amount_minor', 10000);
    }

    public function test_superadmin_can_read_business_reminders(): void
    {
        $admin = User::factory()->create(['is_superadmin' => true]);
        $business = $this->createBusiness('Asia/Karachi');
        $statement = $this->createManualFinalizedStatement($business, 15000, Carbon::now()->addDays(2));

        // Create an event
        app(CommercialBillingReminderService::class)->createReminderEvent(
            businessId: $business->id,
            statementId: $statement->id,
            statementNumber: $statement->statement_number,
            eventType: 'pre_due',
            currency: 'PKR',
            amountDueMinor: 15000,
            dueAt: $statement->due_at,
            coverageState: 'none'
        );

        $response = $this->actingAs($admin)
            ->getJson("/api/v1/superadmin/commercial-billing/businesses/{$business->id}/reminders")
            ->assertOk();

        $response->assertJsonPath('data.state', 'action_required');
        $response->assertJsonPath('data.outstanding.amount_minor', 15000);
        $response->assertJsonPath('data.events.0.event_type', 'pre_due');
        $response->assertJsonPath('data.events.0.statement_number', $statement->statement_number);
    }

    public function test_non_superadmin_cannot_access_superadmin_reminders_endpoint(): void
    {
        [$owner, $business] = $this->businessWithRole('owner');

        $this->actingAs($owner)
            ->getJson("/api/v1/superadmin/commercial-billing/businesses/{$business->id}/reminders")
            ->assertForbidden();
    }

    /*
    |--------------------------------------------------------------------------
    | DISABLED POLICY TESTS
    |--------------------------------------------------------------------------
    */

    public function test_command_does_nothing_when_reminders_are_disabled_while_preserving_existing_events(): void
    {
        $dueDate = Carbon::parse('2026-10-15 12:00:00 UTC');
        $business = $this->createBusiness('Asia/Karachi');
        $statement = $this->createManualFinalizedStatement($business, 20000, $dueDate);

        // Pre-create an event
        $reminderService = app(CommercialBillingReminderService::class);
        $reminderService->createReminderEvent(
            businessId: $business->id,
            statementId: $statement->id,
            statementNumber: $statement->statement_number,
            eventType: 'bill_ready',
            currency: 'PKR',
            amountDueMinor: 20000,
            dueAt: $dueDate,
            coverageState: 'none'
        );

        // Disable reminders
        $admin = User::factory()->create(['is_superadmin' => true]);
        app(CommercialPlatformPolicyService::class)->updatePolicy(['reminders_enabled' => false], 'Disabled', (string) $admin->id);

        // Run command on due date
        Carbon::setTestNow(Carbon::parse('2026-10-15 12:00:00 Asia/Karachi'));
        Artisan::call('commercial:process-billing-reminders', ['--business' => $business->id]);

        // No new reminder created
        $this->assertSame(1, CommercialBillingReminderEvent::where('business_billing_statement_id', $statement->id)->count());
        $this->assertTrue(CommercialBillingReminderEvent::where('business_billing_statement_id', $statement->id)->where('event_type', 'bill_ready')->exists());
    }

    /*
    |--------------------------------------------------------------------------
    | HELPERS
    |--------------------------------------------------------------------------
    */

    private function createBusiness(string $timezone = 'Asia/Karachi', string $currency = 'PKR'): Business
    {
        $business = Business::create([
            'name' => 'Reminder Test '.uniqid(),
            'slug' => 'reminder-test-'.uniqid(),
            'type' => 'restaurant',
            'phone' => '+923001234567',
            'currency' => $currency,
            'timezone' => $timezone,
            'is_active' => true,
            'approval_status' => 'approved',
        ]);
        $this->provisionPayPerOrderContract($business, now()->subYears(2));

        return $business;
    }

    private function businessWithRole(string $role): array
    {
        $business = $this->createBusiness('Asia/Karachi');
        $user = User::factory()->create();
        BusinessMember::create([
            'business_id' => $business->id,
            'user_id' => $user->id,
            'role' => $role,
            'is_active' => true,
        ]);

        return [$user, $business];
    }

    private function createManualFinalizedStatement(
        Business $business,
        int $outstandingMinor,
        Carbon $dueAt,
        string $currency = 'PKR'
    ): BusinessBillingStatement {
        return BusinessBillingStatement::create([
            'business_id' => $business->id,
            'statement_number' => 'STMT-'.uniqid(),
            'period_start' => Carbon::now()->subDays(14),
            'period_end' => Carbon::now()->subDays(7),
            'billable_orders' => 5,
            'eligible_order_value_minor' => 100000,
            'gross_fee_minor' => $outstandingMinor,
            'adjustments_minor' => 0,
            'final_payable_minor' => $outstandingMinor,
            'settled_minor' => 0,
            'outstanding_minor' => $outstandingMinor,
            'currency' => $currency,
            'statement_status' => BusinessBillingStatement::STATUS_FINALIZED,
            'collection_status' => BusinessBillingStatement::COLLECTION_UNPAID,
            'finalized_at' => Carbon::now()->subDays(7),
            'due_at' => $dueAt,
        ]);
    }

    private function createFinalizedStatement(Business $business, int $orderAmountMinor, Carbon $periodEnd): BusinessBillingStatement
    {
        app(CommercialPricingVersionService::class)->create($business->id, [
            'billing_model' => 'percentage',
            'rate_basis_points' => 1000,
            'billable_sources' => ['web'],
            'eligible_value_components' => ['items'],
            'discount_treatment' => 'after_discount',
            'charge_trigger' => 'completed',
            'billing_cycle' => 'per_order',
            'currency' => $business->currency ?: 'PKR',
            'effective_from' => Carbon::parse('2026-09-01'),
        ]);

        $periodStart = $periodEnd->copy()->subDays(7);
        $customer = Customer::create([
            'business_id' => $business->id,
            'name' => 'Reminder Customer',
            'phone' => '+92300'.random_int(1000000, 9999999),
        ]);
        $order = RestaurantOrder::create([
            'business_id' => $business->id,
            'customer_id' => $customer->id,
            'order_number' => 'REM-'.uniqid(),
            'status' => 'completed',
            'fulfillment_type' => 'delivery',
            'subtotal' => number_format($orderAmountMinor / 100, 2, '.', ''),
            'delivery_fee' => '0.00',
            'discount' => '0.00',
            'total' => number_format($orderAmountMinor / 100, 2, '.', ''),
            'payment_method' => 'cod',
            'payment_status' => 'pending',
            'source' => 'web',
            'is_test' => false,
            'placed_at' => $periodStart->copy()->addHour(),
            'completed_at' => $periodStart->copy()->addHour(),
        ]);
        RestaurantOrderItem::create([
            'restaurant_order_id' => $order->id,
            'item_name_snapshot' => 'Meal',
            'unit_price' => number_format($orderAmountMinor / 100, 2, '.', ''),
            'quantity' => 1,
            'variant_price_adjustment' => '0.00',
            'line_total' => number_format($orderAmountMinor / 100, 2, '.', ''),
        ]);

        app(CommercialOrderBillingService::class)->process($order->id);

        $statement = app(CommercialStatementService::class)->generateDraft($business->id, $periodStart, $periodEnd);

        return app(CommercialStatementService::class)->finalize($statement);
    }

    private function createPendingPayment(Business $business, int $amountMinor, string $currency = 'PKR'): CommercialPayment
    {
        return CommercialPayment::create([
            'business_id' => $business->id,
            'amount_minor' => $amountMinor,
            'currency' => $currency,
            'payment_method' => 'bank_transfer',
            'external_reference' => 'REF-'.uniqid(),
            'status' => CommercialPayment::STATUS_PENDING,
            'submitted_at' => now(),
            'submitted_by_type' => 'user',
            'submitted_by_id' => (string) User::factory()->create()->id,
        ]);
    }
}
