<?php

namespace Tests\Feature;

use App\Domain\Billing\BillingContractService;
use App\Domain\SubscriptionBilling\BusinessSubscriptionService;
use App\Domain\SubscriptionBilling\SubscriptionPlanVersionService;
use App\Models\Business;
use App\Models\BusinessBillingContract;
use App\Models\BusinessMember;
use App\Models\BusinessSubscription;
use App\Models\Plan;
use App\Models\SubscriptionAuditRecord;
use App\Models\SubscriptionInvoice;
use App\Models\SubscriptionPayment;
use App\Models\SubscriptionPaymentAllocation;
use App\Models\SubscriptionPlanVersion;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class TrialExtensionAdminTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        CarbonImmutable::setTestNow('2026-01-02 12:00:00 UTC');
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    public function test_superadmin_can_extend_an_unbilled_trial_and_audit_old_and_new_dates(): void
    {
        [$business, $subscription] = $this->unbilledMonthlyTrial('safe-v1', BusinessSubscriptionService::POLICY_V1_PRORATED_SIGNUP_ANCHOR);
        $admin = User::factory()->create(['is_superadmin' => true]);
        $preview = $this->actingAs($admin, 'sanctum')->postJson($this->route($business, 'preview'), ['new_trial_ends_on' => '2026-02-01'])
            ->assertOk()->assertJsonPath('data.financially_safe', true)->assertJsonPath('data.business_timezone', 'Asia/Karachi')
            ->assertJsonPath('data.proposed_billing_anchor_day', 1);

        $key = (string) Str::uuid();
        $this->postJson($this->route($business, 'confirm'), [
            'new_trial_ends_on' => '2026-02-01', 'reason' => 'Approved launch delay', 'idempotency_key' => $key,
            'state_version' => $preview->json('data.state_version'),
        ])->assertOk()->assertJsonPath('data.idempotent_replay', false);

        $subscription->refresh();
        $this->assertSame('2026-02-01 18:59:59', $subscription->trial_ends_at->setTimezone('UTC')->format('Y-m-d H:i:s'));
        $this->assertSame('trialing', $subscription->status);
        $this->assertDatabaseHas('subscription_audit_records', [
            'business_id' => $business->id,
            'business_subscription_id' => $subscription->id,
            'actor_id' => $admin->id,
            'event_type' => 'subscription_trial_extended',
        ]);
        $record = SubscriptionAuditRecord::query()->where('event_type', 'subscription_trial_extended')->sole();
        $this->assertSame('2026-01-15T00:00:00+00:00', $record->old_values['trial_ends_at']);
        $this->assertSame('Approved launch delay', $record->metadata['reason']);
        $this->assertSame($key, $record->metadata['idempotency_key']);
    }

    public function test_duplicate_idempotent_confirmation_returns_original_result_without_second_audit(): void
    {
        [$business, , $version] = $this->unbilledMonthlyTrial('duplicate-v2', BusinessSubscriptionService::POLICY_V2_FULL_MONTH_TRIAL_ANCHOR);
        $admin = User::factory()->create(['is_superadmin' => true]);
        $preview = $this->actingAs($admin, 'sanctum')->postJson($this->route($business, 'preview'), ['new_trial_ends_on' => '2026-02-01'])->assertOk();
        $payload = ['new_trial_ends_on' => '2026-02-01', 'reason' => 'Service disruption', 'idempotency_key' => (string) Str::uuid(), 'state_version' => $preview->json('data.state_version')];
        $this->postJson($this->route($business, 'confirm'), $payload)->assertOk();
        $this->postJson($this->route($business, 'confirm'), $payload)->assertOk()->assertJsonPath('data.idempotent_replay', true);
        $this->assertDatabaseCount('subscription_audit_records', 3); // trial-start, first invoice, and extension audit
        $this->assertSame(BusinessSubscriptionService::POLICY_V2_FULL_MONTH_TRIAL_ANCHOR, SubscriptionAuditRecord::query()->where('event_type', 'subscription_trial_extended')->sole()->metadata['policy_version']);
        $extended = BusinessSubscription::query()->where('business_id', $business->id)->sole();
        $this->assertSame(1, $extended->billing_anchor_day);
        $this->assertSame('2026-03-01 18:59:59', $extended->current_period_end->setTimezone('UTC')->format('Y-m-d H:i:s'));
        $invoice = SubscriptionInvoice::query()->where('subscription_id', $extended->id)->sole();
        $this->assertSame($version->id, $invoice->plan_version_id);
        $this->assertSame((int) $version->price_minor, (int) $invoice->final_payable_minor);
        $this->assertSame('full_calendar_month', $invoice->plan_snapshot['proration']['policy']);
        $this->assertSame($extended->trial_ends_at->toIso8601String(), $invoice->due_at->toIso8601String());
    }

    public function test_unpaid_finalized_initial_invoice_is_superseded_and_replaced_without_rewriting_its_snapshot(): void
    {
        [$business, , $invoice] = $this->monthlyWithFinalizedInvoice('finalized');
        $admin = User::factory()->create(['is_superadmin' => true]);
        $columns = ['business_id', 'subscription_id', 'invoice_number', 'plan_version_id', 'period_start', 'period_end', 'amount_minor', 'adjustments_minor', 'final_payable_minor', 'settled_minor', 'currency', 'due_at', 'finalized_at', 'plan_snapshot', 'receiving_accounts_snapshot'];
        $before = array_intersect_key($invoice->getRawOriginal(), array_flip($columns));
        $preview = $this->actingAs($admin, 'sanctum')->postJson($this->route($business, 'preview'), ['new_trial_ends_on' => '2026-02-01'])
            ->assertOk()->assertJsonPath('data.financially_safe', true)
            ->assertJsonPath('data.invoice_impact.current_invoice.id', $invoice->id)
            ->assertJsonPath('data.invoice_impact.replacement_invoice.policy_version', BusinessSubscriptionService::POLICY_V1_PRORATED_SIGNUP_ANCHOR)
            ->assertJsonPath('data.invoice_impact.replacement_invoice.proration.policy', 'anchored_cycle_seconds_half_up');
        $replacementPreview = $preview->json('data.invoice_impact.replacement_invoice');
        $this->assertSame($invoice->due_at->toIso8601String(), $preview->json('data.invoice_impact.current_invoice.due_at'));
        $this->assertSame($preview->json('data.proposed_trial_ends_at'), $replacementPreview['due_at']);
        $this->assertSame($invoice->plan_version_id, $replacementPreview['plan_version_id']);
        $expectedAmount = intdiv(($invoice->plan_snapshot['price_minor'] * $replacementPreview['proration']['entitled_seconds']) + intdiv($replacementPreview['proration']['full_cycle_seconds'], 2), $replacementPreview['proration']['full_cycle_seconds']);
        $this->assertSame($expectedAmount, $replacementPreview['amount_minor']);

        $response = $this->postJson($this->route($business, 'confirm'), [
            'new_trial_ends_on' => '2026-02-01', 'reason' => 'Approved extension after service interruption', 'idempotency_key' => Str::uuid(), 'state_version' => $preview->json('data.state_version'),
        ])->assertOk();
        $replacement = SubscriptionInvoice::query()->findOrFail($response->json('data.replacement_invoice_id'));
        $original = $invoice->fresh();
        $after = array_intersect_key($original->getRawOriginal(), array_flip($columns));
        ksort($before);
        ksort($after);
        $this->assertSame($before['plan_snapshot'], $after['plan_snapshot']);
        foreach (array_diff($columns, ['plan_snapshot']) as $column) $this->assertSame($before[$column], $after[$column], $column.' remains historically unchanged');
        $this->assertSame('superseded', $original->invoice_status);
        $this->assertSame('superseded', $original->collection_status);
        $this->assertSame(0, (int) $original->outstanding_minor);
        $this->assertSame($invoice->id, $replacement->plan_snapshot['supersedes_invoice_id']);
        $this->assertSame('Approved extension after service interruption', $replacement->plan_snapshot['supersession_reason']);
        $this->assertSame($expectedAmount, (int) $replacement->final_payable_minor);
        $this->assertSame($replacementPreview['due_at'], $replacement->due_at->toIso8601String());
        $this->assertSame(1, SubscriptionInvoice::query()->where('subscription_id', $invoice->subscription_id)->where('invoice_status', 'finalized')->count());
        $billingStatus = app(\App\Domain\SubscriptionBilling\SubscriptionBillingReadService::class)->resolveBillingStatus($business, CarbonImmutable::now());
        $this->assertSame((int) $replacement->final_payable_minor, $billingStatus->outstandingMinor);
        $this->assertSame((int) $replacement->final_payable_minor, $billingStatus->billedMinor);
        $this->actingAs($admin, 'sanctum')->getJson('/api/v1/superadmin/subscription-billing/businesses/'.$business->id.'/invoices?invoice_status=superseded')
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $invoice->id)->assertJsonPath('data.0.collection_status', 'superseded');
        $this->getJson('/api/v1/superadmin/subscription-billing/businesses/'.$business->id.'/invoices?outstanding_only=1')
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $replacement->id);
        $owner = User::factory()->create();
        BusinessMember::create(['business_id' => $business->id, 'user_id' => $owner->id, 'role' => 'owner', 'is_active' => true]);
        $this->actingAs($owner, 'sanctum')->withHeader('X-Business-Id', $business->id)
            ->getJson('/api/v1/subscription-billing/invoices')
            ->assertOk()->assertJsonCount(2, 'data')
            ->assertJsonFragment(['id' => $invoice->id, 'invoice_status' => 'superseded', 'collection_status' => 'superseded', 'outstanding_minor' => 0])
            ->assertJsonFragment(['id' => $replacement->id, 'invoice_status' => 'finalized', 'collection_status' => 'unpaid', 'outstanding_minor' => (int) $replacement->final_payable_minor]);
        $this->actingAs($owner, 'sanctum')->withHeader('X-Business-Id', $business->id)
            ->getJson('/api/v1/subscription-billing/overview')
            ->assertOk()->assertJsonPath('data.outstanding_minor', (int) $replacement->final_payable_minor)
            ->assertJsonPath('data.payment_submission.eligible', true);
        $lifecycle = app(\App\Domain\SubscriptionBilling\SubscriptionLifecycleService::class)->evaluate($invoice->subscription_id, CarbonImmutable::now());
        $this->assertSame('trialing', $lifecycle->status);
        $extensionAudit = SubscriptionAuditRecord::query()->where('event_type', 'subscription_trial_extended')->sole();
        $this->assertSame('Approved extension after service interruption', $extensionAudit->metadata['reason']);
        $this->assertSame($replacement->id, $extensionAudit->metadata['replacement_invoice_id']);
    }

    public function test_v2_finalized_invoice_replacement_uses_full_month_price_and_pinned_version(): void
    {
        [$business, $subscription, $original, $version] = $this->monthlyWithFinalizedInvoice('v2-replacement', BusinessSubscriptionService::POLICY_V2_FULL_MONTH_TRIAL_ANCHOR);
        $admin = User::factory()->create(['is_superadmin' => true]);
        $preview = $this->actingAs($admin, 'sanctum')->postJson($this->route($business, 'preview'), ['new_trial_ends_on' => '2026-02-01'])
            ->assertOk()->assertJsonPath('data.financially_safe', true)
            ->assertJsonPath('data.invoice_impact.replacement_invoice.policy_version', BusinessSubscriptionService::POLICY_V2_FULL_MONTH_TRIAL_ANCHOR)
            ->assertJsonPath('data.invoice_impact.replacement_invoice.proration.policy', 'full_calendar_month');
        $this->assertSame((int) $version->price_minor, $preview->json('data.invoice_impact.replacement_invoice.amount_minor'));
        $result = $this->postJson($this->route($business, 'confirm'), [
            'new_trial_ends_on' => '2026-02-01', 'reason' => 'V2 trial adjustment', 'idempotency_key' => Str::uuid(), 'state_version' => $preview->json('data.state_version'),
        ])->assertOk();
        $replacement = SubscriptionInvoice::query()->findOrFail($result->json('data.replacement_invoice_id'));
        $this->assertSame('superseded', $original->fresh()->invoice_status);
        $this->assertSame($version->id, $replacement->plan_version_id);
        $this->assertSame((int) $version->price_minor, (int) $replacement->final_payable_minor);
        $this->assertSame($original->id, $replacement->plan_snapshot['supersedes_invoice_id']);
        $this->assertSame($subscription->fresh()->trial_ends_at->toIso8601String(), $replacement->due_at->toIso8601String());
    }

    public function test_pending_and_verified_payment_claims_block_extension(): void
    {
        foreach ([SubscriptionPayment::STATUS_PENDING, SubscriptionPayment::STATUS_VERIFIED] as $claimStatus) {
            [$business] = $this->unbilledMonthlyTrial('claim-'.$claimStatus, BusinessSubscriptionService::POLICY_V1_PRORATED_SIGNUP_ANCHOR);
            $this->payment($business, $claimStatus);
            $admin = User::factory()->create(['is_superadmin' => true]);
            $this->actingAs($admin, 'sanctum')->postJson($this->route($business, 'preview'), ['new_trial_ends_on' => '2026-02-01'])
                ->assertOk()->assertJsonPath('data.financially_safe', false)
                ->assertJsonPath('data.blocking_reason', 'A payment claim is pending verification or verified. Resolve the existing claim before changing the trial.');
        }
    }

    public function test_verified_allocations_and_partial_settlement_block_initial_invoice_replacement(): void
    {
        [$business, , $invoice] = $this->monthlyWithFinalizedInvoice('partial-settlement');
        $payment = $this->payment($business, SubscriptionPayment::STATUS_VERIFIED);
        $invoice->update(['settled_minor' => 1, 'outstanding_minor' => (int) $invoice->final_payable_minor - 1, 'collection_status' => 'partial']);
        SubscriptionPaymentAllocation::create(['subscription_payment_id' => $payment->id, 'subscription_invoice_id' => $invoice->id, 'business_id' => $business->id, 'amount_minor' => 1]);
        $admin = User::factory()->create(['is_superadmin' => true]);
        $this->actingAs($admin, 'sanctum')->postJson($this->route($business, 'preview'), ['new_trial_ends_on' => '2026-02-01'])
            ->assertOk()->assertJsonPath('data.financially_safe', false)
            ->assertJsonPath('data.blocking_reason', 'The initial invoice has a settlement, allocation, or balance mismatch and cannot be safely replaced.');
        $this->assertDatabaseHas('subscription_invoices', ['id' => $invoice->id, 'invoice_status' => 'finalized', 'collection_status' => 'partial', 'settled_minor' => 1]);
        $this->assertDatabaseHas('subscription_payment_allocations', ['subscription_payment_id' => $payment->id, 'subscription_invoice_id' => $invoice->id, 'amount_minor' => 1]);
        $this->assertSame(SubscriptionPayment::STATUS_VERIFIED, $payment->fresh()->status);
    }

    public function test_later_finalized_invoice_and_expired_trial_are_blocked(): void
    {
        [$business, $subscription, $invoice] = $this->monthlyWithFinalizedInvoice('later-invoice');
        SubscriptionInvoice::create([
            'business_id' => $business->id, 'subscription_id' => $subscription->id, 'invoice_number' => 'LATER-'.Str::upper(Str::random(10)), 'plan_version_id' => $subscription->plan_version_id,
            'period_start' => $invoice->period_end, 'period_end' => CarbonImmutable::instance($invoice->period_end)->addMonth(), 'amount_minor' => 1000, 'adjustments_minor' => 0, 'final_payable_minor' => 1000,
            'settled_minor' => 0, 'outstanding_minor' => 1000, 'currency' => 'PKR', 'invoice_status' => 'finalized', 'collection_status' => 'unpaid',
            'issued_at' => '2026-01-10 UTC', 'due_at' => $invoice->period_end, 'finalized_at' => '2026-01-10 UTC', 'plan_snapshot' => $invoice->plan_snapshot, 'receiving_accounts_snapshot' => [],
        ]);
        $admin = User::factory()->create(['is_superadmin' => true]);
        $this->actingAs($admin, 'sanctum')->postJson($this->route($business, 'preview'), ['new_trial_ends_on' => '2026-02-01'])
            ->assertOk()->assertJsonPath('data.financially_safe', false)
            ->assertJsonPath('data.blocking_reason', 'More than one finalized invoice exists for this subscription. Reconcile later billing periods before extending the trial.');

        [$expiredBusiness, $expiredSubscription] = $this->unbilledMonthlyTrial('expired-trial', BusinessSubscriptionService::POLICY_V1_PRORATED_SIGNUP_ANCHOR);
        $expiredSubscription->update(['trial_ends_at' => '2026-01-01 UTC']);
        $this->postJson($this->route($expiredBusiness, 'preview'), ['new_trial_ends_on' => '2026-02-01'])
            ->assertOk()->assertJsonPath('data.financially_safe', false)
            ->assertJsonPath('data.blocking_reason', 'This trial has already expired and cannot be extended.');
    }

    public function test_repeated_extensions_chain_supersession_and_keep_one_collectible_invoice(): void
    {
        [$business, $subscription, $firstInvoice] = $this->monthlyWithFinalizedInvoice('repeat');
        $admin = User::factory()->create(['is_superadmin' => true]);
        $firstPreview = $this->actingAs($admin, 'sanctum')->postJson($this->route($business, 'preview'), ['new_trial_ends_on' => '2026-02-01'])->assertOk();
        $firstResult = $this->postJson($this->route($business, 'confirm'), ['new_trial_ends_on' => '2026-02-01', 'reason' => 'First extension', 'idempotency_key' => Str::uuid(), 'state_version' => $firstPreview->json('data.state_version')])->assertOk();
        $secondPreview = $this->postJson($this->route($business, 'preview'), ['new_trial_ends_on' => '2026-03-01'])->assertOk()->assertJsonPath('data.financially_safe', true);
        $secondResult = $this->postJson($this->route($business, 'confirm'), ['new_trial_ends_on' => '2026-03-01', 'reason' => 'Second approved extension', 'idempotency_key' => Str::uuid(), 'state_version' => $secondPreview->json('data.state_version')])->assertOk();
        $this->assertSame('superseded', $firstInvoice->fresh()->invoice_status);
        $firstReplacement = SubscriptionInvoice::query()->findOrFail($firstResult->json('data.replacement_invoice_id'));
        $this->assertSame('superseded', $firstReplacement->invoice_status);
        $secondReplacement = SubscriptionInvoice::query()->findOrFail($secondResult->json('data.replacement_invoice_id'));
        $this->assertSame($firstInvoice->id, $firstReplacement->plan_snapshot['supersedes_invoice_id']);
        $this->assertSame($firstReplacement->id, $secondReplacement->plan_snapshot['supersedes_invoice_id']);
        $this->assertSame(1, SubscriptionInvoice::query()->where('subscription_id', $subscription->id)->where('invoice_status', 'finalized')->where('outstanding_minor', '>', 0)->count());
        $this->assertDatabaseHas('subscription_audit_records', ['event_type' => 'subscription_invoice_superseded', 'business_subscription_id' => $subscription->id]);
    }

    public function test_paid_service_period_from_another_subscription_cannot_overlap_the_extended_trial(): void
    {
        [$business, $current, $version] = $this->unbilledMonthlyTrial('paid-overlap', BusinessSubscriptionService::POLICY_V1_PRORATED_SIGNUP_ANCHOR);
        $prior = BusinessSubscription::create([
            'business_id' => $business->id, 'plan_id' => $version->plan_id, 'plan_version_id' => $version->id, 'status' => 'expired', 'currency' => 'PKR',
            'trial_started_at' => '2025-12-01 UTC', 'trial_ends_at' => '2025-12-15 UTC', 'current_period_start' => '2025-12-15 UTC', 'current_period_end' => '2026-02-10 UTC',
            'billing_anchor_day' => 1, 'current_guard' => null,
        ]);
        SubscriptionInvoice::create([
            'business_id' => $business->id, 'subscription_id' => $prior->id, 'invoice_number' => 'PAID-'.Str::upper(Str::random(10)), 'plan_version_id' => $version->id,
            'period_start' => '2026-01-15 UTC', 'period_end' => '2026-02-10 UTC', 'amount_minor' => 1000, 'adjustments_minor' => 0, 'final_payable_minor' => 1000,
            'settled_minor' => 1000, 'outstanding_minor' => 0, 'currency' => 'PKR', 'invoice_status' => 'finalized', 'collection_status' => 'paid',
            'issued_at' => '2026-01-01 UTC', 'due_at' => '2026-01-15 UTC', 'finalized_at' => '2026-01-01 UTC', 'plan_snapshot' => ['policy_version' => BusinessSubscriptionService::POLICY_V1_PRORATED_SIGNUP_ANCHOR], 'receiving_accounts_snapshot' => [],
        ]);
        $admin = User::factory()->create(['is_superadmin' => true]);
        $this->actingAs($admin, 'sanctum')->postJson($this->route($business, 'preview'), ['new_trial_ends_on' => '2026-02-01'])
            ->assertOk()->assertJsonPath('data.financially_safe', false)
            ->assertJsonPath('data.invoice_impact.overlaps_existing_paid_coverage', true)
            ->assertJsonPath('data.blocking_reason', 'The requested dates overlap service coverage with settled funds or immutable payment allocations.');
        $this->assertSame('2026-01-15T00:00:00+00:00', $current->fresh()->trial_ends_at->toIso8601String());
    }

    public function test_ppo_business_and_non_superadmin_are_denied_and_invalid_or_stale_requests_fail(): void
    {
        $business = $this->business('ppo');
        app(BillingContractService::class)->create($business->id, BusinessBillingContract::MODEL_PAY_PER_ORDER, CarbonImmutable::parse('2026-01-01 UTC'), 'PPO');
        $admin = User::factory()->create(['is_superadmin' => true]);
        $this->actingAs($admin, 'sanctum')->postJson($this->route($business, 'preview'), ['new_trial_ends_on' => '2026-02-01'])
            ->assertOk()->assertJsonPath('data.financially_safe', false);
        $owner = User::factory()->create();
        BusinessMember::create(['business_id' => $business->id, 'user_id' => $owner->id, 'role' => 'owner', 'is_active' => true]);
        $this->actingAs($owner, 'sanctum')->postJson($this->route($business, 'preview'), ['new_trial_ends_on' => '2026-02-01'])->assertForbidden();
        $manager = User::factory()->create();
        BusinessMember::create(['business_id' => $business->id, 'user_id' => $manager->id, 'role' => 'manager', 'is_active' => true]);
        $this->actingAs($manager, 'sanctum')->postJson($this->route($business, 'preview'), ['new_trial_ends_on' => '2026-02-01'])->assertForbidden();

        [$safeBusiness] = $this->unbilledMonthlyTrial('invalid', BusinessSubscriptionService::POLICY_V1_PRORATED_SIGNUP_ANCHOR);
        $this->actingAs($admin, 'sanctum')->postJson($this->route($safeBusiness, 'preview'), ['new_trial_ends_on' => '2026-01-02'])->assertOk()->assertJsonPath('data.financially_safe', false);
        $this->postJson($this->route($safeBusiness, 'preview'), ['new_trial_ends_on' => '2026-02-30'])->assertUnprocessable();
        $this->postJson($this->route($safeBusiness, 'confirm'), ['new_trial_ends_on' => '2026-02-01', 'reason' => '', 'idempotency_key' => Str::uuid(), 'state_version' => str_repeat('0', 64)])->assertUnprocessable();

        $preview = $this->postJson($this->route($safeBusiness, 'preview'), ['new_trial_ends_on' => '2026-02-01'])->assertOk();
        $safeBusiness->update(['is_active' => false]);
        $this->postJson($this->route($safeBusiness, 'confirm'), ['new_trial_ends_on' => '2026-02-01', 'reason' => 'Test stale state', 'idempotency_key' => Str::uuid(), 'state_version' => $preview->json('data.state_version')])->assertStatus(409)->assertJsonPath('message', 'TRIAL_EXTENSION_STALE_PREVIEW: Billing, access, or trial state changed. Preview the action again.');
        $this->assertFalse($safeBusiness->fresh()->is_active);
    }

    public function test_confirmation_rejects_reused_idempotency_key_with_different_intent(): void
    {
        [$business] = $this->unbilledMonthlyTrial('idem-conflict', BusinessSubscriptionService::POLICY_V1_PRORATED_SIGNUP_ANCHOR);
        $admin = User::factory()->create(['is_superadmin' => true]);
        $preview = $this->actingAs($admin, 'sanctum')->postJson($this->route($business, 'preview'), ['new_trial_ends_on' => '2026-02-01'])->assertOk();
        $key = (string) Str::uuid();
        $this->postJson($this->route($business, 'confirm'), ['new_trial_ends_on' => '2026-02-01', 'reason' => 'First reason', 'idempotency_key' => $key, 'state_version' => $preview->json('data.state_version')])->assertOk();
        $this->postJson($this->route($business, 'confirm'), ['new_trial_ends_on' => '2026-02-01', 'reason' => 'Different reason', 'idempotency_key' => $key, 'state_version' => $preview->json('data.state_version')])->assertStatus(409);
    }

    public function test_two_distinct_confirmations_from_one_preview_make_the_second_stale(): void
    {
        [$business] = $this->unbilledMonthlyTrial('concurrent-preview', BusinessSubscriptionService::POLICY_V1_PRORATED_SIGNUP_ANCHOR);
        $admin = User::factory()->create(['is_superadmin' => true]);
        $preview = $this->actingAs($admin, 'sanctum')->postJson($this->route($business, 'preview'), ['new_trial_ends_on' => '2026-02-01'])->assertOk();
        $stateVersion = $preview->json('data.state_version');
        $this->postJson($this->route($business, 'confirm'), ['new_trial_ends_on' => '2026-02-01', 'reason' => 'First administrator confirmation', 'idempotency_key' => Str::uuid(), 'state_version' => $stateVersion])->assertOk();
        $this->postJson($this->route($business, 'confirm'), ['new_trial_ends_on' => '2026-02-01', 'reason' => 'Second administrator confirmation', 'idempotency_key' => Str::uuid(), 'state_version' => $stateVersion])->assertStatus(409);
        $this->assertDatabaseCount('subscription_audit_records', 3);
    }

    public function test_business_security_suspension_remains_in_place_after_a_safe_extension(): void
    {
        [$business] = $this->unbilledMonthlyTrial('security-suspended', BusinessSubscriptionService::POLICY_V1_PRORATED_SIGNUP_ANCHOR);
        $business->update(['is_active' => false, 'metadata' => ['suspension_type' => 'security']]);
        $admin = User::factory()->create(['is_superadmin' => true]);
        $preview = $this->actingAs($admin, 'sanctum')->postJson($this->route($business, 'preview'), ['new_trial_ends_on' => '2026-02-01'])
            ->assertOk()->assertJsonPath('data.access_status.allowed', false)->assertJsonPath('data.financially_safe', true);
        $this->postJson($this->route($business, 'confirm'), [
            'new_trial_ends_on' => '2026-02-01', 'reason' => 'Security review delay', 'idempotency_key' => Str::uuid(), 'state_version' => $preview->json('data.state_version'),
        ])->assertOk();
        $this->assertFalse($business->fresh()->is_active);
        $this->assertSame('security', $business->fresh()->metadata['suspension_type']);
    }

    public function test_state_preview_from_another_business_cannot_authorize_confirmation(): void
    {
        [$businessA] = $this->unbilledMonthlyTrial('cross-a', BusinessSubscriptionService::POLICY_V1_PRORATED_SIGNUP_ANCHOR);
        [$businessB] = $this->unbilledMonthlyTrial('cross-b', BusinessSubscriptionService::POLICY_V1_PRORATED_SIGNUP_ANCHOR);
        $admin = User::factory()->create(['is_superadmin' => true]);
        $previewB = $this->actingAs($admin, 'sanctum')->postJson($this->route($businessB, 'preview'), ['new_trial_ends_on' => '2026-02-01'])->assertOk();
        $this->postJson($this->route($businessA, 'confirm'), [
            'new_trial_ends_on' => '2026-02-01', 'reason' => 'Cross-business attempt', 'idempotency_key' => Str::uuid(), 'state_version' => $previewB->json('data.state_version'),
        ])->assertStatus(409);
        $this->assertSame('2026-01-15T00:00:00+00:00', BusinessSubscription::query()->where('business_id', $businessA->id)->sole()->trial_ends_at->toIso8601String());
    }

    private function unbilledMonthlyTrial(string $suffix, string $policy): array
    {
        $business = $this->business($suffix);
        $business->update(['timezone' => 'Asia/Karachi']);
        app(BillingContractService::class)->create($business->id, BusinessBillingContract::MODEL_MONTHLY_SUBSCRIPTION, CarbonImmutable::parse('2026-01-01 UTC'), 'Monthly test');
        $version = $this->version($suffix);
        $subscription = BusinessSubscription::create([
            'business_id' => $business->id, 'plan_id' => $version->plan_id, 'plan_version_id' => $version->id, 'status' => 'trialing', 'currency' => 'PKR',
            'trial_started_at' => CarbonImmutable::parse('2026-01-01 UTC'), 'trial_ends_at' => CarbonImmutable::parse('2026-01-15 UTC'),
            'current_period_start' => CarbonImmutable::parse('2026-01-15 UTC'), 'current_period_end' => CarbonImmutable::parse('2026-02-15 UTC'),
            'billing_anchor_day' => 1, 'current_guard' => 'current',
        ]);
        SubscriptionAuditRecord::create(['business_id' => $business->id, 'business_subscription_id' => $subscription->id, 'event_type' => 'subscription_trial_started', 'metadata' => ['policy_version' => $policy]]);

        return [$business->fresh(), $subscription->fresh(), $version];
    }

    private function monthlyWithFinalizedInvoice(string $suffix, string $policy = BusinessSubscriptionService::POLICY_V1_PRORATED_SIGNUP_ANCHOR): array
    {
        $business = $this->business($suffix);
        $business->update(['timezone' => 'Asia/Karachi']);
        app(BillingContractService::class)->create($business->id, BusinessBillingContract::MODEL_MONTHLY_SUBSCRIPTION, CarbonImmutable::parse('2026-01-01 UTC'), 'Monthly test');
        $version = $this->version($suffix);
        $subscription = app(BusinessSubscriptionService::class)->startTrial($business->id, $version->id, CarbonImmutable::parse('2026-01-01 UTC'), null, $policy);
        $invoice = SubscriptionInvoice::query()->where('subscription_id', $subscription->id)->sole();

        return [$business, $subscription, $invoice, $version];
    }

    private function version(string $suffix): SubscriptionPlanVersion
    {
        $plan = Plan::create(['id' => 'trial-plan-'.Str::random(8), 'name' => 'Trial '.$suffix, 'slug' => 'trial-'.$suffix.'-'.Str::lower(Str::random(6)), 'price_monthly' => 0, 'currency' => 'PKR', 'max_staff_users' => 5, 'features' => [], 'is_public' => true, 'is_active' => true]);
        return app(SubscriptionPlanVersionService::class)->create($plan->id, ['price_minor' => 1000, 'currency' => 'PKR', 'staff_limit' => 5, 'features_snapshot' => []], CarbonImmutable::parse('2026-01-01 UTC'), 'Test', null);
    }

    private function business(string $suffix): Business
    {
        return Business::create(['name' => 'Trial '.$suffix, 'slug' => 'trial-'.$suffix.'-'.Str::lower(Str::random(6)), 'type' => 'restaurant', 'phone' => '+923001234567', 'currency' => 'PKR', 'timezone' => 'UTC', 'is_active' => true, 'approval_status' => 'approved']);
    }

    private function payment(Business $business, string $status): SubscriptionPayment
    {
        return SubscriptionPayment::create(['business_id' => $business->id, 'amount_minor' => 1000, 'currency' => 'PKR', 'payment_method' => 'bank_transfer', 'external_reference' => 'trial-'.Str::random(8), 'status' => $status, 'submitted_at' => now(), 'submitted_by_type' => 'user', 'submitted_by_id' => User::factory()->create()->id, 'idempotency_key' => (string) Str::uuid()]);
    }

    private function route(Business $business, string $action): string
    {
        return "/api/v1/superadmin/subscription-billing/businesses/{$business->id}/trial-extension/{$action}";
    }
}
