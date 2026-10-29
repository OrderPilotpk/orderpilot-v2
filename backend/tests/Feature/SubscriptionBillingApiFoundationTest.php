<?php

namespace Tests\Feature;

use App\Domain\Billing\BillingContractService;
use App\Domain\SubscriptionBilling\BusinessSubscriptionService;
use App\Domain\SubscriptionBilling\SubscriptionPlanVersionService;
use App\Models\Business;
use App\Models\BusinessBillingContract;
use App\Models\BusinessMember;
use App\Models\BusinessSubscription;
use App\Models\CommercialReceivingAccount;
use App\Models\CommercialAuditRecord;
use App\Models\Plan;
use App\Models\SubscriptionInvoice;
use App\Models\SubscriptionPayment;
use App\Models\SubscriptionPaymentProof;
use App\Models\SubscriptionAuditRecord;
use App\Models\SubscriptionPlanVersion;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class SubscriptionBillingApiFoundationTest extends TestCase
{
    use RefreshDatabase;

    public function test_public_catalog_uses_only_current_public_active_financial_versions(): void
    {
        $current = $this->version('public-current', 1200, isPublic: true, isActive: true, effectiveFrom: '2026-01-01', legacyPrice: 999999);
        $this->version('future', 2200, isPublic: true, isActive: true, effectiveFrom: '2027-01-01');
        $historical = $this->version('historical', 3200, isPublic: true, isActive: true, effectiveFrom: '2025-01-01', effectiveUntil: '2026-01-01');
        $this->version('internal', 4200, isPublic: false, isActive: true, effectiveFrom: '2026-01-01');
        $this->version('inactive', 5200, isPublic: true, isActive: false, effectiveFrom: '2026-01-01');

        CarbonImmutable::setTestNow('2026-10-08 12:00:00 UTC');
        try {
            $response = $this->getJson('/api/v1/subscription-billing/plans')->assertOk();
        } finally {
            CarbonImmutable::setTestNow();
        }

        $response->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.version_id', $current->id)
            ->assertJsonPath('data.0.price_minor', 1200)
            ->assertJsonMissingPath('data.0.reason')
            ->assertJsonMissingPath('data.0.created_by');

        $admin = User::factory()->create(['is_superadmin' => true]);
        $adminCatalog = $this->actingAs($admin, 'sanctum')->getJson('/api/v1/superadmin/subscription-billing/plans')->assertOk()->json('data');
        $this->assertCount(5, $adminCatalog);
        $this->assertContains($historical->id, collect($adminCatalog)->pluck('version_id')->all());
    }

    public function test_monthly_overview_returns_canonical_contract_subscription_and_financial_snapshot(): void
    {
        [$business, $subscription, $invoice, $version] = $this->monthly('overview');
        $owner = $this->member($business, 'owner');

        $this->actingAs($owner, 'sanctum')->withHeader('X-Business-Id', $business->id)
            ->getJson('/api/v1/subscription-billing/overview')
            ->assertOk()
            ->assertJsonPath('data.billing_model', BusinessBillingContract::MODEL_MONTHLY_SUBSCRIPTION)
            ->assertJsonPath('data.subscription.id', $subscription->id)
            ->assertJsonPath('data.subscription.plan.version_id', $version->id)
            ->assertJsonPath('data.subscription.plan.price_minor', 1000)
            ->assertJsonPath('data.outstanding_minor', $invoice->outstanding_minor)
            ->assertJsonPath('data.payment_submission.eligible', true);
    }

    public function test_ppo_and_contractless_overviews_do_not_fabricate_monthly_subscriptions(): void
    {
        $ppo = $this->business('ppo');
        app(BillingContractService::class)->create($ppo->id, BusinessBillingContract::MODEL_PAY_PER_ORDER, CarbonImmutable::parse('2026-01-01 UTC'), 'PPO fixture');
        $contractless = $this->business('contractless');

        foreach ([[$ppo, BusinessBillingContract::MODEL_PAY_PER_ORDER], [$contractless, 'unclassified']] as [$business, $model]) {
            $owner = $this->member($business, 'owner');
            $this->actingAs($owner, 'sanctum')->withHeader('X-Business-Id', $business->id)
                ->getJson('/api/v1/subscription-billing/overview')
                ->assertOk()
                ->assertJsonPath('data.billing_model', $model)
                ->assertJsonPath('data.subscription', null)
                ->assertJsonPath('data.payment_submission.eligible', false);
            $admin = User::factory()->create(['is_superadmin' => true]);
            $this->actingAs($admin, 'sanctum')->getJson('/api/v1/superadmin/subscription-billing/businesses/'.$business->id)
                ->assertOk()
                ->assertJsonPath('data.billing_model', $model)
                ->assertJsonPath('data.billing_status', null);
        }
    }

    public function test_tenant_invoice_list_detail_filters_paginates_and_preserves_snapshots(): void
    {
        [$business, , $invoice] = $this->monthly('invoices');
        $manager = $this->member($business, 'manager');

        $this->actingAs($manager, 'sanctum')->withHeader('X-Business-Id', $business->id)
            ->getJson('/api/v1/subscription-billing/invoices?collection_status=unpaid&per_page=1')
            ->assertOk()
            ->assertJsonPath('data.0.id', $invoice->id)
            ->assertJsonPath('data.0.final_payable_minor', $invoice->final_payable_minor)
            ->assertJsonPath('data.0.plan_snapshot.price_minor', 1000)
            ->assertJsonPath('meta.total', 1);

        $this->actingAs($manager, 'sanctum')->withHeader('X-Business-Id', $business->id)
            ->getJson('/api/v1/subscription-billing/invoices/'.$invoice->id)
            ->assertOk()
            ->assertJsonPath('data.outstanding_minor', $invoice->outstanding_minor)
            ->assertJsonStructure(['data' => ['period_start', 'period_end', 'due_at', 'invoice_status', 'collection_status', 'receiving_accounts_snapshot']]);

        $this->actingAs($manager, 'sanctum')->withHeader('X-Business-Id', $business->id)
            ->getJson('/api/v1/subscription-billing/invoices?collection_status=paid')
            ->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_cross_tenant_invoice_idor_is_denied(): void
    {
        [$one] = $this->monthly('idor-one');
        [$two, , $otherInvoice] = $this->monthly('idor-two');
        $owner = $this->member($one, 'owner');

        $this->actingAs($owner, 'sanctum')->withHeader('X-Business-Id', $one->id)
            ->getJson('/api/v1/subscription-billing/invoices/'.$otherInvoice->id)
            ->assertNotFound();
        $this->assertNotSame($one->id, $two->id);
    }

    public function test_owner_and_manager_can_read_finance_but_operator_cannot(): void
    {
        [$business] = $this->monthly('roles');
        foreach (['owner', 'manager'] as $role) {
            $user = $this->member($business, $role);
            $this->actingAs($user, 'sanctum')->withHeader('X-Business-Id', $business->id)
                ->getJson('/api/v1/subscription-billing/invoices')->assertOk();
        }
        $operator = $this->member($business, 'operator');
        $this->actingAs($operator, 'sanctum')->withHeader('X-Business-Id', $business->id)
            ->getJson('/api/v1/subscription-billing/invoices')->assertForbidden();
    }

    public function test_suspended_owner_retains_billing_recovery_reads(): void
    {
        [$business, $subscription] = $this->monthly('suspended');
        $subscription->update(['status' => 'suspended']);
        $owner = $this->member($business, 'owner');
        $this->receivingAccount();

        foreach (['overview', 'invoices', 'payments', 'receiving-accounts'] as $path) {
            $this->actingAs($owner, 'sanctum')->withHeader('X-Business-Id', $business->id)
                ->getJson('/api/v1/subscription-billing/'.$path)->assertOk();
        }
    }

    public function test_superadmin_overview_and_subscription_filters_are_grounded_in_monthly_records(): void
    {
        [$activeBusiness] = $this->monthly('admin-active', 'active');
        [$suspendedBusiness] = $this->monthly('admin-suspended', 'suspended');
        $admin = User::factory()->create(['is_superadmin' => true]);

        $this->actingAs($admin, 'sanctum')->getJson('/api/v1/superadmin/subscription-billing/overview')
            ->assertOk()
            ->assertJsonPath('data.effective_monthly_businesses', 2)
            ->assertJsonPath('data.subscriptions_by_status.active', 1)
            ->assertJsonPath('data.subscriptions_by_status.suspended', 1)
            ->assertJsonPath('data.suspended_subscriptions', 1)
            ->assertJsonPath('data.unpaid_invoices', 2);

        $this->actingAs($admin, 'sanctum')->getJson('/api/v1/superadmin/subscription-billing/businesses?status=suspended&search=admin-suspended')
            ->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.business.id', $suspendedBusiness->id);
        $this->actingAs($admin, 'sanctum')->getJson('/api/v1/superadmin/subscription-billing/businesses/'.$activeBusiness->id)
            ->assertOk()
            ->assertJsonPath('data.billing_model', BusinessBillingContract::MODEL_MONTHLY_SUBSCRIPTION)
            ->assertJsonPath('data.active_staff_count', 0)
            ->assertJsonStructure(['data' => ['current_contract' => ['id', 'effective_from', 'effective_until'], 'billing_status' => ['state', 'state_label', 'due_today_minor'], 'access' => ['new_managed_orders_allowed', 'restriction_reason'], 'recent_subscription_activity']]);
    }

    public function test_operational_hold_is_audited_idempotent_and_never_clears_security_or_monthly_payment_gate(): void
    {
        $ppo = $this->business('hold-ppo');
        $other = $this->business('hold-other');
        app(BillingContractService::class)->create($ppo->id, BusinessBillingContract::MODEL_PAY_PER_ORDER, CarbonImmutable::parse('2026-01-01 UTC'), 'Hold test');
        [$monthly, , $monthlyInvoice] = $this->monthly('hold-monthly');
        $invoiceFields = ['invoice_status', 'collection_status', 'final_payable_minor', 'settled_minor', 'outstanding_minor', 'due_at'];
        $invoiceSnapshot = $monthlyInvoice->only($invoiceFields);
        $owner = $this->member($ppo, 'owner');
        $admin = User::factory()->create(['is_superadmin' => true]);
        $base = '/api/v1/superadmin/subscription-billing/businesses/'.$ppo->id.'/operational-hold/';

        $this->actingAs($owner, 'sanctum')->postJson($base.'preview', ['hold' => true])->assertForbidden();
        $preview = $this->actingAs($admin, 'sanctum')->postJson($base.'preview', ['hold' => true])
            ->assertOk()->assertJsonPath('data.current_access.allowed', true)
            ->assertJsonPath('data.proposed_access.allowed', false)
            ->assertJsonPath('data.proposed_ai_access.allowed', false)->json('data');
        $key = (string) Str::uuid();
        $body = ['hold' => true, 'reason' => 'Manual financial review', 'idempotency_key' => $key, 'state_version' => $preview['state_version']];
        $this->postJson($base.'confirm', $body)->assertOk()->assertJsonPath('data.held', true)
            ->assertJsonPath('data.access.allowed', false)->assertJsonPath('data.idempotent_replay', false);
        $this->postJson($base.'confirm', $body)->assertOk()->assertJsonPath('data.idempotent_replay', true);
        $this->postJson($base.'confirm', [...$body, 'reason' => 'Different request'])->assertStatus(409);
        $this->assertSame('financial', $ppo->fresh()->metadata['operational_hold']);
        $this->assertNull($other->fresh()->metadata['operational_hold'] ?? null);
        $this->assertSame(1, SubscriptionAuditRecord::query()->where('business_id', $ppo->id)->where('event_type', 'operational_hold_applied')->count());
        $this->assertDatabaseHas('subscription_audit_records', ['business_id' => $ppo->id, 'event_type' => 'operational_hold_applied', 'actor_id' => $admin->id]);

        $ppo->fresh()->update(['is_active' => false]);
        $release = $this->postJson($base.'preview', ['hold' => false])->assertOk()
            ->assertJsonPath('data.security_suspended', true)->assertJsonPath('data.proposed_access.allowed', false)->json('data');
        $this->postJson($base.'confirm', ['hold' => false, 'reason' => 'Review complete', 'idempotency_key' => (string) Str::uuid(), 'state_version' => $release['state_version']])
            ->assertOk()->assertJsonPath('data.access.allowed', false);
        $this->assertFalse((bool) $ppo->fresh()->is_active);
        $this->assertNull($ppo->fresh()->metadata['operational_hold'] ?? null);

        $monthlyBase = '/api/v1/superadmin/subscription-billing/businesses/'.$monthly->id.'/operational-hold/';
        $monthlyPreview = $this->postJson($monthlyBase.'preview', ['hold' => true])->assertOk()
            ->assertJsonPath('data.proposed_access.reason_code', 'MONTHLY_PAYMENT_REQUIRED')
            ->assertJsonFragment(['restriction_codes' => ['OPERATIONAL_HOLD', 'MONTHLY_PAYMENT_REQUIRED']])->json('data');
        $this->postJson($monthlyBase.'confirm', ['hold' => true, 'reason' => 'Monthly review', 'idempotency_key' => (string) Str::uuid(), 'state_version' => $monthlyPreview['state_version']])->assertOk();
        $monthlyOwner = $this->member($monthly, 'owner');
        $this->actingAs($monthlyOwner, 'sanctum')->withHeader('X-Business-Id', $monthly->id)
            ->getJson('/api/v1/subscription-billing/overview')->assertOk();
        $this->actingAs($admin, 'sanctum');
        $monthlyRelease = $this->postJson($monthlyBase.'preview', ['hold' => false])->assertOk()
            ->assertJsonPath('data.proposed_access.allowed', false)
            ->assertJsonFragment(['restriction_codes' => ['MONTHLY_PAYMENT_REQUIRED']])->json('data');
        $this->postJson($monthlyBase.'confirm', ['hold' => false, 'reason' => 'Monthly review complete', 'idempotency_key' => (string) Str::uuid(), 'state_version' => $monthlyRelease['state_version']])
            ->assertOk()->assertJsonPath('data.access.allowed', false);
        $this->assertEquals($invoiceSnapshot, $monthlyInvoice->fresh()->only($invoiceFields));
    }

    public function test_operational_hold_requires_fresh_preview_and_reason(): void
    {
        $business = $this->business('hold-stale');
        $admin = User::factory()->create(['is_superadmin' => true]);
        $base = '/api/v1/superadmin/subscription-billing/businesses/'.$business->id.'/operational-hold/';
        $preview = $this->actingAs($admin, 'sanctum')->postJson($base.'preview', ['hold' => true])->assertOk()->json('data');
        $body = ['hold' => true, 'reason' => 'Review', 'idempotency_key' => (string) Str::uuid(), 'state_version' => $preview['state_version']];
        $this->postJson($base.'confirm', [...$body, 'reason' => ' '])->assertUnprocessable();
        $business->metadata = ['review_note' => 'changed'];
        $business->save();
        $this->postJson($base.'confirm', $body)->assertStatus(409);
        $this->assertDatabaseCount('subscription_audit_records', 0);
        $this->assertNull($business->fresh()->metadata['operational_hold'] ?? null);

        $fresh = $this->postJson($base.'preview', ['hold' => true])->assertOk()->json('data');
        $this->postJson($base.'confirm', [...$body, 'state_version' => $fresh['state_version']])->assertOk()->assertJsonPath('data.access.allowed', false);
        $release = $this->postJson($base.'preview', ['hold' => false])->assertOk()->assertJsonPath('data.proposed_access.allowed', true)->json('data');
        $this->postJson($base.'confirm', ['hold' => false, 'reason' => 'Review complete', 'idempotency_key' => (string) Str::uuid(), 'state_version' => $release['state_version']])
            ->assertOk()->assertJsonPath('data.access.allowed', true);
    }

    public function test_business_billing_activity_merges_authoritative_ledgers_with_pagination_and_business_isolation(): void
    {
        $business = $this->business('audit-feed');
        $other = $this->business('audit-feed-other');
        $admin = User::factory()->create(['is_superadmin' => true]);
        $actor = User::factory()->create(['name' => 'Billing Reviewer']);
        $path = '/api/v1/superadmin/subscription-billing/businesses/'.$business->id.'/audit';

        $switch = CommercialAuditRecord::create(['business_id' => $business->id, 'action' => 'billing_model_switch_confirmed', 'auditable_type' => 'billing_contract', 'auditable_id' => 'contract-1', 'actor_type' => 'user', 'actor_id' => $actor->id, 'reason' => 'Approved cutoff', 'old_values' => ['model' => 'pay_per_order'], 'new_values' => ['model' => 'monthly_subscription']]);
        $paymentEvent = SubscriptionAuditRecord::create(['business_id' => $business->id, 'event_type' => 'subscription_payment_verified', 'actor_id' => $actor->id, 'metadata' => ['reason' => 'Receipt verified']]);
        $holdEvent = SubscriptionAuditRecord::create(['business_id' => $business->id, 'event_type' => 'operational_hold_applied', 'metadata' => ['reason' => 'Risk review']]);
        $otherEvent = SubscriptionAuditRecord::create(['business_id' => $other->id, 'event_type' => 'subscription_payment_verified', 'metadata' => ['reason' => 'Other tenant']]);
        foreach ([[$switch, '2026-10-01 09:00:00'], [$paymentEvent, '2026-10-02 09:00:00'], [$holdEvent, '2026-10-03 09:00:00'], [$otherEvent, '2026-10-04 09:00:00']] as [$record, $timestamp]) {
            \Illuminate\Support\Facades\DB::table($record->getTable())->where('id', $record->id)->update(['created_at' => $timestamp, 'updated_at' => $timestamp]);
        }

        $this->actingAs($admin, 'sanctum')->getJson($path.'?page=1&per_page=1')->assertOk()
            ->assertJsonPath('meta.total', 3)->assertJsonPath('meta.current_page', 1)
            ->assertJsonPath('data.0.action', 'operational_hold_applied')
            ->assertJsonPath('data.0.source', 'subscription');
        $this->getJson($path.'?page=2&per_page=1')->assertOk()
            ->assertJsonPath('meta.current_page', 2)->assertJsonPath('data.0.action', 'subscription_payment_verified')
            ->assertJsonPath('data.0.actor.name', 'Billing Reviewer');
        $this->getJson($path.'?page=3&per_page=1')->assertOk()
            ->assertJsonPath('data.0.action', 'billing_model_switch_confirmed')
            ->assertJsonPath('data.0.reason', 'Approved cutoff');
        $this->getJson('/api/v1/superadmin/subscription-billing/businesses/'.$business->id.'/audit?page=999999&per_page=1')
            ->assertOk()->assertJsonPath('meta.current_page', 3)->assertJsonPath('meta.total', 3);
        $this->actingAs($this->member($business, 'owner'), 'sanctum')->getJson($path)->assertForbidden();
    }

    public function test_business360_separates_configured_entitlement_from_authoritative_runtime_restrictions(): void
    {
        [$business, $subscription] = $this->monthly('feature-truth', 'suspended');
        $admin = User::factory()->create(['is_superadmin' => true]);
        $path = '/api/v1/superadmin/businesses/'.$business->id;

        $this->actingAs($admin, 'sanctum')->getJson($path)->assertOk()
            ->assertJsonPath('data.feature_access.2.featureKey', 'ai_bot')
            ->assertJsonPath('data.feature_access.2.configuredEntitlement', true)
            ->assertJsonPath('data.feature_access.2.runtimeAccess.state', 'blocked')
            ->assertJsonPath('data.feature_access.2.runtimeAccess.reason_code', 'MONTHLY_PAYMENT_REQUIRED');

        $business->update(['metadata' => ['operational_hold' => 'financial']]);
        $this->getJson($path)->assertOk()
            ->assertJsonPath('data.feature_access.2.runtimeAccess.reason_code', 'OPERATIONAL_HOLD');

        $business->update(['is_active' => false]);
        $this->getJson($path)->assertOk()
            ->assertJsonPath('data.feature_access.2.runtimeAccess.reason_code', 'SECURITY_SUSPENSION')
            ->assertJsonPath('data.feature_access.7.runtimeAccess.state', 'configuration_only');

        $this->assertSame('suspended', $subscription->fresh()->status);
    }

    public function test_superadmin_can_list_filter_and_paginate_business_invoices(): void
    {
        [$business, $subscription, $unpaid] = $this->monthly('admin-invoices');
        $partial = $this->additionalInvoice($subscription, ['collection_status' => 'partial', 'settled_minor' => 400, 'outstanding_minor' => 600, 'period_start' => '2026-02-01 00:00:00 UTC', 'period_end' => '2026-03-01 00:00:00 UTC', 'issued_at' => '2026-03-02 00:00:00 UTC']);
        $paid = $this->additionalInvoice($subscription, ['collection_status' => 'paid', 'settled_minor' => 1000, 'outstanding_minor' => 0, 'period_start' => '2026-03-01 00:00:00 UTC', 'period_end' => '2026-04-01 00:00:00 UTC', 'issued_at' => '2026-03-03 00:00:00 UTC']);
        $void = $this->additionalInvoice($subscription, ['invoice_status' => 'void', 'collection_status' => 'unpaid', 'outstanding_minor' => 1000, 'period_start' => '2026-04-01 00:00:00 UTC', 'period_end' => '2026-05-01 00:00:00 UTC', 'issued_at' => '2026-03-04 00:00:00 UTC']);
        $admin = User::factory()->create(['is_superadmin' => true]);
        $path = '/api/v1/superadmin/subscription-billing/businesses/'.$business->id.'/invoices';

        $this->actingAs($admin, 'sanctum')->getJson($path.'?collection_status=partial&per_page=1')
            ->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('meta.per_page', 1)->assertJsonPath('data.0.id', $partial->id);
        $this->actingAs($admin, 'sanctum')->getJson($path.'?outstanding_only=1')
            ->assertOk()->assertJsonPath('meta.total', 2)
            ->assertJsonFragment(['id' => $unpaid->id])->assertJsonFragment(['id' => $partial->id])
            ->assertJsonMissing(['id' => $paid->id])->assertJsonMissing(['id' => $void->id]);
        $this->actingAs($admin, 'sanctum')->getJson($path.'?invoice_status=void&period_start=2026-04-01&period_end=2026-05-01')
            ->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.id', $void->id);
    }

    public function test_superadmin_invoice_detail_is_business_scoped_and_exposes_only_safe_snapshots(): void
    {
        [$business, $subscription, $invoice] = $this->monthly('admin-invoice-detail', 'suspended');
        $invoice = $this->additionalInvoice($subscription, [
            'plan_snapshot' => ['plan_id' => 'historical-plan', 'price_minor' => 1000, 'features' => ['historical' => true]],
            'receiving_accounts_snapshot' => [['method' => 'bank_transfer', 'account_number' => '123', 'instructions' => 'Pay here', 'private_path' => 'private/never-leak.pdf']],
        ]);
        BusinessBillingContract::query()->where('business_id', $business->id)->whereNull('effective_until')->update(['effective_until' => CarbonImmutable::parse('2026-04-01 UTC')]);
        app(BillingContractService::class)->create($business->id, BusinessBillingContract::MODEL_PAY_PER_ORDER, CarbonImmutable::parse('2026-04-01 UTC'), 'Switched after historical invoice');
        [$otherBusiness, , $otherInvoice] = $this->monthly('admin-invoice-other');
        $admin = User::factory()->create(['is_superadmin' => true]);
        $path = '/api/v1/superadmin/subscription-billing/businesses/'.$business->id.'/invoices/';

        $response = $this->actingAs($admin, 'sanctum')->getJson($path.$invoice->id)->assertOk();
        $response->assertJsonPath('data.id', $invoice->id)
            ->assertJsonPath('data.plan_snapshot.plan_id', 'historical-plan')
            ->assertJsonPath('data.receiving_accounts_snapshot.0.account_number', '123')
            ->assertJsonMissingPath('data.receiving_accounts_snapshot.0.private_path');
        $this->actingAs($admin, 'sanctum')->getJson($path.$otherInvoice->id)->assertNotFound();
        $this->assertNotSame($business->id, $otherBusiness->id);
    }

    public function test_only_superadmins_can_read_admin_invoice_routes(): void
    {
        [$business] = $this->monthly('admin-invoice-roles');
        $path = '/api/v1/superadmin/subscription-billing/businesses/'.$business->id.'/invoices';

        foreach (['owner', 'manager', 'operator'] as $role) {
            $this->actingAs($this->member($business, $role), 'sanctum')->getJson($path)->assertForbidden();
        }
    }

    public function test_superadmin_payment_queue_defaults_to_pending_and_supports_filters(): void
    {
        [$one] = $this->monthly('queue-one');
        [$two] = $this->monthly('queue-two');
        $pending = $this->payment($one, SubscriptionPayment::STATUS_PENDING, 'QUEUE-ONE');
        $this->payment($two, SubscriptionPayment::STATUS_VERIFIED, 'QUEUE-TWO');
        $admin = User::factory()->create(['is_superadmin' => true]);

        $this->actingAs($admin, 'sanctum')->getJson('/api/v1/superadmin/subscription-billing/payments')
            ->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.id', $pending->id);
        $this->actingAs($admin, 'sanctum')->getJson('/api/v1/superadmin/subscription-billing/payments?status=verified&business_id='.$two->id)
            ->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.external_reference', 'QUEUE-TWO');
    }

    public function test_read_apis_do_not_leak_proof_storage_or_private_account_metadata(): void
    {
        [$business] = $this->monthly('no-leaks');
        $owner = $this->member($business, 'owner');
        $payment = $this->payment($business, SubscriptionPayment::STATUS_PENDING, 'PRIVATE');
        SubscriptionPaymentProof::create(['subscription_payment_id' => $payment->id, 'business_id' => $business->id, 'storage_disk' => 'local', 'file_path' => 'private/secret.pdf', 'original_name' => 'receipt.pdf', 'mime_type' => 'application/pdf', 'file_size_bytes' => 10, 'sha256' => hash('sha256', 'proof'), 'uploaded_at' => now(), 'uploaded_by_type' => 'user', 'uploaded_by_id' => $owner->id]);
        $this->receivingAccount();

        $paymentPayload = $this->actingAs($owner, 'sanctum')->withHeader('X-Business-Id', $business->id)
            ->getJson('/api/v1/subscription-billing/payments/'.$payment->id)->assertOk()->getContent();
        $accountsPayload = $this->actingAs($owner, 'sanctum')->withHeader('X-Business-Id', $business->id)
            ->getJson('/api/v1/subscription-billing/receiving-accounts')->assertOk()->getContent();

        $this->assertStringNotContainsString('private/secret.pdf', $paymentPayload);
        $this->assertStringNotContainsString('storage_disk', $paymentPayload);
        $this->assertStringNotContainsString('sha256', $paymentPayload);
        $this->assertStringNotContainsString('is_active', $accountsPayload);
        $this->assertStringNotContainsString('created_at', $accountsPayload);
    }

    private function monthly(string $suffix, string $status = 'trialing'): array
    {
        $business = $this->business($suffix);
        app(BillingContractService::class)->create($business->id, BusinessBillingContract::MODEL_MONTHLY_SUBSCRIPTION, CarbonImmutable::parse('2026-01-01 UTC'), 'Monthly API fixture');
        $version = $this->version($suffix, 1000, effectiveFrom: '2026-01-01');
        $subscription = app(BusinessSubscriptionService::class)->startTrial($business->id, $version->id, CarbonImmutable::parse('2026-01-01 UTC'));
        if ($status !== 'trialing') $subscription->update(['status' => $status]);

        return [$business, $subscription->fresh(), SubscriptionInvoice::query()->where('subscription_id', $subscription->id)->sole(), $version];
    }

    private function version(string $suffix, int $price, bool $isPublic = true, bool $isActive = true, string $effectiveFrom = '2026-01-01', ?string $effectiveUntil = null, int $legacyPrice = 0): SubscriptionPlanVersion
    {
        $plan = Plan::create(['id' => 'api-plan-'.uniqid(), 'name' => 'API '.$suffix, 'slug' => 'api-'.$suffix.'-'.uniqid(), 'description' => 'Public description', 'price_monthly' => $legacyPrice, 'price_yearly' => 0, 'currency' => 'PKR', 'max_staff_users' => 99, 'features' => ['legacy' => true], 'is_public' => $isPublic, 'is_active' => $isActive]);

        return app(SubscriptionPlanVersionService::class)->create($plan->id, ['price_minor' => $price, 'currency' => 'PKR', 'staff_limit' => 3, 'features_snapshot' => ['ai_bot' => true]], CarbonImmutable::parse($effectiveFrom.' UTC'), 'API fixture', $effectiveUntil ? CarbonImmutable::parse($effectiveUntil.' UTC') : null);
    }

    private function business(string $suffix): Business
    {
        return Business::create(['name' => 'API '.$suffix, 'slug' => 'api-business-'.$suffix.'-'.uniqid(), 'type' => 'restaurant', 'phone' => '+923001234567', 'currency' => 'PKR', 'timezone' => 'UTC', 'is_active' => true, 'approval_status' => 'approved']);
    }

    private function member(Business $business, string $role): User
    {
        $user = User::factory()->create();
        BusinessMember::create(['business_id' => $business->id, 'user_id' => $user->id, 'role' => $role, 'is_active' => true]);

        return $user;
    }

    private function payment(Business $business, string $status, string $reference): SubscriptionPayment
    {
        return SubscriptionPayment::create(['business_id' => $business->id, 'amount_minor' => 100, 'currency' => 'PKR', 'payment_method' => 'bank_transfer', 'external_reference' => $reference, 'status' => $status, 'submitted_at' => now(), 'submitted_by_type' => 'user', 'submitted_by_id' => User::factory()->create()->id, 'idempotency_key' => uniqid('api-payment-', true)]);
    }

    private function additionalInvoice(BusinessSubscription $subscription, array $overrides = []): SubscriptionInvoice
    {
        return SubscriptionInvoice::create(array_replace([
            'business_id' => $subscription->business_id,
            'subscription_id' => $subscription->id,
            'invoice_number' => 'SUB-API-'.uniqid(),
            'plan_version_id' => $subscription->plan_version_id,
            'period_start' => '2026-02-01 00:00:00 UTC',
            'period_end' => '2026-03-01 00:00:00 UTC',
            'amount_minor' => 1000,
            'adjustments_minor' => 0,
            'final_payable_minor' => 1000,
            'settled_minor' => 0,
            'outstanding_minor' => 1000,
            'currency' => 'PKR',
            'invoice_status' => 'finalized',
            'collection_status' => 'unpaid',
            'issued_at' => '2026-02-01 00:00:00 UTC',
            'due_at' => '2026-02-01 00:00:00 UTC',
            'finalized_at' => '2026-02-01 00:00:00 UTC',
            'plan_snapshot' => ['plan_id' => $subscription->plan_id, 'price_minor' => 1000],
            'receiving_accounts_snapshot' => [],
        ], $overrides));
    }

    private function receivingAccount(): void
    {
        if (! CommercialReceivingAccount::query()->where('method', 'bank_transfer')->exists()) {
            CommercialReceivingAccount::create(['method' => 'bank_transfer', 'label' => 'Bank', 'provider_name' => 'Test Bank', 'account_title' => 'OrderPilot', 'account_number' => '123456', 'is_active' => true, 'display_order' => 1]);
        }
    }
}
