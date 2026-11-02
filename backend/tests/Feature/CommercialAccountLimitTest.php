<?php

namespace Tests\Feature;

use App\Domain\CommercialBilling\CommercialAccountExposureService;
use App\Domain\CommercialBilling\CommercialAccountLimitService;
use App\Domain\CommercialBilling\CommercialPaymentService;
use App\Models\BillingAdjustment;
use App\Models\Business;
use App\Models\BusinessBillingStatement;
use App\Models\BusinessBillingStatementItem;
use App\Models\BusinessMember;
use App\Models\CommercialAuditRecord;
use App\Models\CommercialBillingAccountControl;
use App\Models\Customer;
use App\Models\OrderBillingEntry;
use App\Models\RestaurantOrder;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CommercialAccountLimitTest extends TestCase
{
    use RefreshDatabase;

    private int $periodOffset = 1;

    public function test_account_limit_config_lifecycle_validation_and_audit(): void
    {
        $admin = User::factory()->create(['is_superadmin' => true]);
        $owner = User::factory()->create();
        $business = $this->business('PKR');
        BusinessMember::create(['business_id' => $business->id, 'user_id' => $owner->id, 'role' => 'owner', 'is_active' => true]);

        // 1. No control => not_configured
        $getRes = $this->actingAs($admin)->getJson("/api/v1/superadmin/commercial-billing/businesses/{$business->id}/account-limit")->assertOk();
        $getRes->assertJsonPath('data.configured', false)
            ->assertJsonPath('data.account_limit', null)
            ->assertJsonPath('data.state', 'not_configured')
            ->assertJsonPath('data.exposure.amount_minor', 0)
            ->assertJsonPath('data.remaining_headroom_minor', null)
            ->assertJsonPath('data.over_limit_minor', null);

        // 2. Validation: zero is rejected
        $this->actingAs($admin)->patchJson("/api/v1/superadmin/commercial-billing/businesses/{$business->id}/account-limit", [
            'account_limit_minor' => 0,
            'reason' => 'Zero is not allowed',
        ])->assertStatus(422);

        // 3. Validation: reason is required
        $this->actingAs($admin)->patchJson("/api/v1/superadmin/commercial-billing/businesses/{$business->id}/account-limit", [
            'account_limit_minor' => 6000000,
            'reason' => '',
        ])->assertStatus(422);

        // 4. Tenant cannot mutate
        $this->actingAs($owner)->patchJson("/api/v1/superadmin/commercial-billing/businesses/{$business->id}/account-limit", [
            'account_limit_minor' => 6000000,
            'reason' => 'Owner attempt',
        ])->assertForbidden();

        // 5. SuperAdmin can set limit with reason
        $patchRes = $this->actingAs($admin)->patchJson("/api/v1/superadmin/commercial-billing/businesses/{$business->id}/account-limit", [
            'account_limit_minor' => 6000000,
            'reason' => 'Approved initial ceiling',
        ])->assertOk();

        $patchRes->assertJsonPath('data.configured', true)
            ->assertJsonPath('data.account_limit.amount_minor', 6000000)
            ->assertJsonPath('data.account_limit.currency', 'PKR')
            ->assertJsonPath('data.state', 'within_limit');

        // Audit check
        $audit = CommercialAuditRecord::withoutGlobalScopes()
            ->where('business_id', $business->id)
            ->where('action', 'account_limit_updated')
            ->first();
        $this->assertNotNull($audit);
        $this->assertSame('user', $audit->actor_type);
        $this->assertSame((string) $admin->id, $audit->actor_id);
        $this->assertSame('Approved initial ceiling', $audit->reason);
        $this->assertSame(6000000, $audit->new_values['account_limit_minor']);
        $this->assertSame('PKR', $audit->new_values['currency']);

        // 6. Configured currency snapshots business currency; mutating business.currency does not reinterpret control currency
        $business->forceFill(['currency' => 'USD'])->save();
        $freshRead = $this->actingAs($admin)->getJson("/api/v1/superadmin/commercial-billing/businesses/{$business->id}/account-limit")->assertOk();
        $freshRead->assertJsonPath('data.account_limit.currency', 'PKR');

        // Restore business currency
        $business->forceFill(['currency' => 'PKR'])->save();

        // 7. SuperAdmin can update limit
        $updateRes = $this->actingAs($admin)->patchJson("/api/v1/superadmin/commercial-billing/businesses/{$business->id}/account-limit", [
            'account_limit_minor' => 8000000,
            'reason' => 'Credit limit increased',
        ])->assertOk();
        $updateRes->assertJsonPath('data.account_limit.amount_minor', 8000000);

        // 8. SuperAdmin can clear limit using null
        $clearRes = $this->actingAs($admin)->patchJson("/api/v1/superadmin/commercial-billing/businesses/{$business->id}/account-limit", [
            'account_limit_minor' => null,
            'reason' => 'Credit facility suspended',
        ])->assertOk();
        $clearRes->assertJsonPath('data.configured', false)
            ->assertJsonPath('data.account_limit', null)
            ->assertJsonPath('data.state', 'not_configured');

        $clearAudit = CommercialAuditRecord::withoutGlobalScopes()
            ->where('business_id', $business->id)
            ->where('action', 'account_limit_cleared')
            ->latest()
            ->first();
        $this->assertNotNull($clearAudit);
        $this->assertNull($clearAudit->new_values['account_limit_minor']);
    }

    public function test_threshold_evaluation_and_headroom_math(): void
    {
        $admin = User::factory()->create(['is_superadmin' => true]);
        $business = $this->business('PKR');

        // Set limit = 6,000,000 minor
        CommercialBillingAccountControl::create([
            'business_id' => $business->id,
            'account_limit_minor' => 6000000,
            'currency' => 'PKR',
        ]);

        // Exposure = 6,000,000 minor via finalized statement
        $this->finalizedStatement($business, 6000000);

        $res = $this->actingAs($admin)->getJson("/api/v1/superadmin/commercial-billing/businesses/{$business->id}/account-limit")->assertOk();
        $res->assertJsonPath('data.state', 'within_limit')
            ->assertJsonPath('data.exposure.amount_minor', 6000000)
            ->assertJsonPath('data.remaining_headroom_minor', 0)
            ->assertJsonPath('data.over_limit_minor', 0);

        // Add 1 minor fee to make exposure = 6,000,001
        $this->chargedEntry($business, 1);

        $res2 = $this->actingAs($admin)->getJson("/api/v1/superadmin/commercial-billing/businesses/{$business->id}/account-limit")->assertOk();
        $res2->assertJsonPath('data.state', 'limit_exceeded')
            ->assertJsonPath('data.exposure.amount_minor', 6000001)
            ->assertJsonPath('data.remaining_headroom_minor', 0)
            ->assertJsonPath('data.over_limit_minor', 1);
    }

    public function test_finalized_outstanding_and_payment_interactions(): void
    {
        $admin = User::factory()->create(['is_superadmin' => true]);
        $business = $this->business('PKR');

        CommercialBillingAccountControl::create([
            'business_id' => $business->id,
            'account_limit_minor' => 1000000,
            'currency' => 'PKR',
        ]);

        $statement = $this->finalizedStatement($business, 500000);

        // Exposure is 500,000
        $res1 = $this->actingAs($admin)->getJson("/api/v1/superadmin/commercial-billing/businesses/{$business->id}/account-limit")->assertOk();
        $res1->assertJsonPath('data.exposure.amount_minor', 500000);

        // Pending payment does NOT reduce exposure
        $paymentService = app(CommercialPaymentService::class);
        $payment = $paymentService->submit($business->id, [
            'amount_minor' => 200000,
            'currency' => 'PKR',
            'payment_method' => 'bank_transfer',
            'external_reference' => 'TX-1234',
        ], 'owner-1');

        $res2 = $this->actingAs($admin)->getJson("/api/v1/superadmin/commercial-billing/businesses/{$business->id}/account-limit")->assertOk();
        $res2->assertJsonPath('data.exposure.amount_minor', 500000);

        // Verified payment DOES reduce statement outstanding => exposure reduces to 300,000
        $paymentService->verify($payment->id, [
            ['statement_id' => $statement->id, 'amount_minor' => 200000],
        ], (string) $admin->id);

        $res3 = $this->actingAs($admin)->getJson("/api/v1/superadmin/commercial-billing/businesses/{$business->id}/account-limit")->assertOk();
        $res3->assertJsonPath('data.exposure.amount_minor', 300000)
            ->assertJsonPath('data.breakdown.finalized_outstanding_minor', 300000);

        // Reversal of verified payment restores statement outstanding => exposure back to 500,000
        $paymentService->reverse($payment->id, 'Bounced cheque', (string) $admin->id);

        $res4 = $this->actingAs($admin)->getJson("/api/v1/superadmin/commercial-billing/businesses/{$business->id}/account-limit")->assertOk();
        $res4->assertJsonPath('data.exposure.amount_minor', 500000)
            ->assertJsonPath('data.breakdown.finalized_outstanding_minor', 500000);
    }

    public function test_unbilled_fees_and_statement_membership_double_count_prevention(): void
    {
        $admin = User::factory()->create(['is_superadmin' => true]);
        $business = $this->business('PKR');

        // 1. Charged unstatemented entry contributes
        $entry1 = $this->chargedEntry($business, 15000);

        // 2. Pending entry does NOT contribute
        $this->pendingEntry($business, 20000);

        // 3. Excluded entry does NOT contribute
        $this->excludedEntry($business, 30000);

        $service = app(CommercialAccountExposureService::class);
        $payload = $service->calculateExposure($business, 'PKR');
        $this->assertSame(15000, $payload['unbilled_fee_minor']);
        $this->assertSame(15000, $payload['exposure_minor']);

        // 4. Statemented / claimed charged entry is NOT counted as unbilled
        $statement = $this->finalizedStatement($business, 15000);
        BusinessBillingStatementItem::create([
            'business_billing_statement_id' => $statement->id,
            'order_billing_entry_id' => $entry1->id,
            'restaurant_order_id' => $entry1->restaurant_order_id,
            'business_id' => $business->id,
            'order_number_snapshot' => $entry1->order_number_snapshot,
            'eligible_value_minor' => $entry1->eligible_value_minor,
            'fee_amount_minor' => $entry1->fee_amount_minor,
            'currency' => 'PKR',
        ]);

        $payloadAfterClaim = $service->calculateExposure($business, 'PKR');
        $this->assertSame(0, $payloadAfterClaim['unbilled_fee_minor'], 'Claimed entry must not be counted in unbilled fees');
        $this->assertSame(15000, $payloadAfterClaim['finalized_outstanding_minor'], 'Claimed entry exists in finalized statement');
        $this->assertSame(15000, $payloadAfterClaim['exposure_minor'], 'Exposure remains 15,000 without double counting');
    }

    public function test_adjustments_accrual_clamping_and_debt_protection(): void
    {
        $business = $this->business('PKR');
        $service = app(CommercialAccountExposureService::class);

        // Finalized statement debt of 100,000
        $this->finalizedStatement($business, 100000);

        // Unbilled fee of 50,000
        $entry = $this->chargedEntry($business, 50000);

        // Open statement
        $openStatement = BusinessBillingStatement::create([
            'business_id' => $business->id,
            'statement_number' => 'STMT-OPEN-'.uniqid(),
            'period_start' => now()->startOfWeek(),
            'period_end' => now()->endOfWeek(),
            'gross_fee_minor' => 0,
            'adjustments_minor' => 0,
            'final_payable_minor' => 0,
            'settled_minor' => 0,
            'outstanding_minor' => 0,
            'currency' => 'PKR',
            'statement_status' => BusinessBillingStatement::STATUS_OPEN,
            'collection_status' => 'pending',
        ]);

        // Positive adjustment linked to open statement: +10,000
        BillingAdjustment::create([
            'business_id' => $business->id,
            'business_billing_statement_id' => $openStatement->id,
            'adjustment_type' => BillingAdjustment::TYPE_MANUAL,
            'amount_minor' => 10000,
            'currency' => 'PKR',
            'reason' => 'Surcharge',
        ]);

        $res1 = $service->calculateExposure($business, 'PKR');
        $this->assertSame(100000, $res1['finalized_outstanding_minor']);
        $this->assertSame(50000, $res1['unbilled_fee_minor']);
        $this->assertSame(10000, $res1['unbilled_adjustments_minor']);
        $this->assertSame(60000, $res1['unbilled_accrued_minor']);
        $this->assertSame(160000, $res1['exposure_minor']);

        // Add large waiver: -80,000
        BillingAdjustment::create([
            'business_id' => $business->id,
            'order_billing_entry_id' => $entry->id,
            'adjustment_type' => BillingAdjustment::TYPE_WAIVER,
            'amount_minor' => -80000,
            'currency' => 'PKR',
            'reason' => 'Goodwill waiver',
        ]);

        $res2 = $service->calculateExposure($business, 'PKR');
        $this->assertSame(50000, $res2['unbilled_fee_minor']);
        $this->assertSame(-70000, $res2['unbilled_adjustments_minor']); // 10,000 - 80,000
        $this->assertSame(0, $res2['unbilled_accrued_minor'], 'Unbilled accrual clamps at zero');
        $this->assertSame(100000, $res2['exposure_minor'], 'Finalized debt is never reduced by negative unbilled adjustments');

        // Verify single count when adjustment is linked both to open statement and charged unclaimed entry
        $dualAdjustment = BillingAdjustment::create([
            'business_id' => $business->id,
            'business_billing_statement_id' => $openStatement->id,
            'order_billing_entry_id' => $entry->id,
            'adjustment_type' => BillingAdjustment::TYPE_MANUAL,
            'amount_minor' => 5000,
            'currency' => 'PKR',
            'reason' => 'Dual linked correction',
        ]);

        // Previous adjustments were -70,000, plus 5,000 = -65,000
        $res3 = $service->calculateExposure($business, 'PKR');
        $this->assertSame(-65000, $res3['unbilled_adjustments_minor']);
    }

    public function test_multi_currency_isolation_and_reporting(): void
    {
        $admin = User::factory()->create(['is_superadmin' => true]);
        $business = $this->business('PKR');

        // Limit configured in PKR
        CommercialBillingAccountControl::create([
            'business_id' => $business->id,
            'account_limit_minor' => 100000,
            'currency' => 'PKR',
        ]);

        // PKR debt: 60,000
        $this->finalizedStatement($business, 60000, 'PKR');

        // USD debt: 5,000
        $this->finalizedStatement($business, 5000, 'USD');

        $res = $this->actingAs($admin)->getJson("/api/v1/superadmin/commercial-billing/businesses/{$business->id}/account-limit")->assertOk();

        // Primary currency evaluates PKR only
        $res->assertJsonPath('data.account_limit.currency', 'PKR')
            ->assertJsonPath('data.account_limit.amount_minor', 100000)
            ->assertJsonPath('data.exposure.currency', 'PKR')
            ->assertJsonPath('data.exposure.amount_minor', 60000)
            ->assertJsonPath('data.state', 'within_limit')
            ->assertJsonPath('data.remaining_headroom_minor', 40000);

        // USD is NOT added to PKR exposure; reported separately
        $otherRes = $res->json('data.other_currency_exposure');
        $this->assertCount(1, $otherRes);
        $this->assertSame('USD', $otherRes[0]['currency']);
        $this->assertSame(5000, $otherRes[0]['exposure_minor']);
    }

    public function test_tenant_read_contract_isolation_and_operator_denial(): void
    {
        $businessA = $this->business('PKR');
        $businessB = $this->business('PKR');

        $ownerA = User::factory()->create();
        $managerA = User::factory()->create();
        $operatorA = User::factory()->create();

        BusinessMember::create(['business_id' => $businessA->id, 'user_id' => $ownerA->id, 'role' => 'owner', 'is_active' => true]);
        BusinessMember::create(['business_id' => $businessA->id, 'user_id' => $managerA->id, 'role' => 'manager', 'is_active' => true]);
        BusinessMember::create(['business_id' => $businessA->id, 'user_id' => $operatorA->id, 'role' => 'operator', 'is_active' => true]);

        CommercialBillingAccountControl::create([
            'business_id' => $businessA->id,
            'account_limit_minor' => 500000,
            'currency' => 'PKR',
        ]);
        $this->finalizedStatement($businessA, 200000);

        // 1. Owner can read overview with account_protection
        $resOwner = $this->actingAs($ownerA)->withHeader('X-Business-Id', $businessA->id)->getJson('/api/v1/billing/overview')->assertOk();
        $resOwner->assertJsonPath('data.account_protection.configured', true)
            ->assertJsonPath('data.account_protection.state', 'within_limit')
            ->assertJsonPath('data.account_protection.account_limit.amount_minor', 500000)
            ->assertJsonPath('data.account_protection.exposure.amount_minor', 200000)
            ->assertJsonPath('data.account_protection.remaining_headroom_minor', 300000);

        // 2. Manager can read overview
        $this->actingAs($managerA)->withHeader('X-Business-Id', $businessA->id)->getJson('/api/v1/billing/overview')->assertOk();

        // 3. Operator is denied
        $this->actingAs($operatorA)->withHeader('X-Business-Id', $businessA->id)->getJson('/api/v1/billing/overview')->assertForbidden();

        // 4. Cross-tenant isolation: Owner A cannot read Business B overview
        $this->actingAs($ownerA)->withHeader('X-Business-Id', $businessB->id)->getJson('/api/v1/billing/overview')->assertForbidden();

        // 5. SuperAdmin reads target business state
        $admin = User::factory()->create(['is_superadmin' => true]);
        $adminRes = $this->actingAs($admin)->getJson("/api/v1/superadmin/commercial-billing/businesses/{$businessA->id}")->assertOk();
        $adminRes->assertJsonPath('data.account_limit.configured', true)
            ->assertJsonPath('data.account_limit.exposure.amount_minor', 200000);
    }

    public function test_no_enforcement_on_limit_exceeded(): void
    {
        $admin = User::factory()->create(['is_superadmin' => true]);
        $business = $this->business('PKR');

        // Set limit = 10,000 minor
        CommercialBillingAccountControl::create([
            'business_id' => $business->id,
            'account_limit_minor' => 10000,
            'currency' => 'PKR',
        ]);

        // Create 50,000 debt => limit exceeded
        $this->finalizedStatement($business, 50000);

        $res = $this->actingAs($admin)->getJson("/api/v1/superadmin/commercial-billing/businesses/{$business->id}/account-limit")->assertOk();
        $this->assertSame('limit_exceeded', $res->json('data.state'));

        // Refresh business from database
        $business->refresh();

        // Assert strictly NO enforcement occurred
        $this->assertTrue($business->is_active, 'business.is_active must NOT be mutated');
        $this->assertSame('active', $business->commercial_billing_status, 'commercial_billing_status must NOT be mutated');
    }

    public function test_mutation_and_audit_are_atomic_rolling_back_on_failure(): void
    {
        $business = $this->business('PKR');

        CommercialAuditRecord::creating(function (): void {
            throw new \RuntimeException('SIMULATED_AUDIT_FAILURE');
        });

        $service = $this->app->make(CommercialAccountLimitService::class);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('SIMULATED_AUDIT_FAILURE');

        try {
            $service->update($business->id, [
                'account_limit_minor' => 5000000,
                'reason' => 'Atomic test',
            ], 'admin-uuid');
        } finally {
            // Confirm the account-control row was rolled back completely and does not exist in DB
            $this->assertDatabaseMissing('commercial_billing_account_controls', [
                'business_id' => $business->id,
            ]);
        }
    }

    public function test_currency_preservation_on_update_and_reconfiguration_snapshot_after_clear(): void
    {
        $admin = User::factory()->create(['is_superadmin' => true]);
        $business = $this->business('PKR');

        // 1. First configuration snapshots PKR
        $this->actingAs($admin)->patchJson("/api/v1/superadmin/commercial-billing/businesses/{$business->id}/account-limit", [
            'account_limit_minor' => 6000000,
            'reason' => 'First config in PKR',
        ])->assertOk()->assertJsonPath('data.account_limit.currency', 'PKR');

        $control = CommercialBillingAccountControl::withoutGlobalScopes()->where('business_id', $business->id)->firstOrFail();
        $this->assertSame('PKR', $control->currency);
        $this->assertSame(6000000, $control->account_limit_minor);

        // 2. Later Business.currency changes to USD
        $business->forceFill(['currency' => 'USD'])->save();

        // 3. SuperAdmin updates limit from 6,000,000 -> 8,000,000
        // The control MUST PRESERVE currency = PKR, not overwrite with USD
        $this->actingAs($admin)->patchJson("/api/v1/superadmin/commercial-billing/businesses/{$business->id}/account-limit", [
            'account_limit_minor' => 8000000,
            'reason' => 'Update existing limit',
        ])->assertOk()->assertJsonPath('data.account_limit.currency', 'PKR')
            ->assertJsonPath('data.account_limit.amount_minor', 8000000);

        $control->refresh();
        $this->assertSame('PKR', $control->currency, 'Control currency must remain PKR when updating existing configured control');
        $this->assertSame(8000000, $control->account_limit_minor);

        // 4. SuperAdmin clears limit => state becomes not_configured
        $this->actingAs($admin)->patchJson("/api/v1/superadmin/commercial-billing/businesses/{$business->id}/account-limit", [
            'account_limit_minor' => null,
            'reason' => 'Clear credit facility',
        ])->assertOk()->assertJsonPath('data.state', 'not_configured');

        $control->refresh();
        $this->assertNull($control->account_limit_minor);

        // 5. Reconfigure after clearing: snapshots the restaurant's CURRENT business currency (USD)
        $this->actingAs($admin)->patchJson("/api/v1/superadmin/commercial-billing/businesses/{$business->id}/account-limit", [
            'account_limit_minor' => 100000,
            'reason' => 'Reconfigure in USD',
        ])->assertOk()->assertJsonPath('data.account_limit.currency', 'USD')
            ->assertJsonPath('data.account_limit.amount_minor', 100000);

        $control->refresh();
        $this->assertSame('USD', $control->currency, 'Reconfiguration after clearing must snapshot current business currency');
        $this->assertSame(100000, $control->account_limit_minor);
    }

    public function test_limit_comparison_uses_control_currency_not_changed_business_currency(): void
    {
        $admin = User::factory()->create(['is_superadmin' => true]);
        $business = $this->business('PKR');

        // Control configured in PKR: 6,000,000
        CommercialBillingAccountControl::create([
            'business_id' => $business->id,
            'account_limit_minor' => 6000000,
            'currency' => 'PKR',
        ]);

        // Business currency changes later to USD
        $business->forceFill(['currency' => 'USD'])->save();

        // Exposure: PKR = 6,500,000, USD = 100
        $this->finalizedStatement($business, 6500000, 'PKR');
        $this->finalizedStatement($business, 100, 'USD');

        $res = $this->actingAs($admin)->getJson("/api/v1/superadmin/commercial-billing/businesses/{$business->id}/account-limit")->assertOk();

        // State must still be limit_exceeded against PKR limit
        $res->assertJsonPath('data.account_limit.currency', 'PKR')
            ->assertJsonPath('data.account_limit.amount_minor', 6000000)
            ->assertJsonPath('data.exposure.currency', 'PKR')
            ->assertJsonPath('data.exposure.amount_minor', 6500000)
            ->assertJsonPath('data.state', 'limit_exceeded')
            ->assertJsonPath('data.over_limit_minor', 500000);

        // USD exposure appears in other_currency_exposure
        $otherRes = $res->json('data.other_currency_exposure');
        $this->assertNotEmpty($otherRes);
        $this->assertSame('USD', $otherRes[0]['currency']);
        $this->assertSame(100, $otherRes[0]['exposure_minor']);
    }

    public function test_other_currency_only_exposure_is_surfaced(): void
    {
        $admin = User::factory()->create(['is_superadmin' => true]);
        $business = $this->business('PKR');

        // Zero exposure in PKR, but exposure exists in EUR
        $this->finalizedStatement($business, 25000, 'EUR');

        $res = $this->actingAs($admin)->getJson("/api/v1/superadmin/commercial-billing/businesses/{$business->id}/account-limit")->assertOk();

        $res->assertJsonPath('data.exposure.currency', 'PKR')
            ->assertJsonPath('data.exposure.amount_minor', 0);

        $other = $res->json('data.other_currency_exposure');
        $this->assertNotEmpty($other);
        $this->assertSame('EUR', $other[0]['currency']);
        $this->assertSame(25000, $other[0]['exposure_minor']);
    }

    public function test_repeated_configuration_does_not_create_duplicate_rows(): void
    {
        $admin = User::factory()->create(['is_superadmin' => true]);
        $business = $this->business('PKR');

        for ($i = 1; $i <= 3; $i++) {
            $this->actingAs($admin)->patchJson("/api/v1/superadmin/commercial-billing/businesses/{$business->id}/account-limit", [
                'account_limit_minor' => $i * 1000000,
                'reason' => "Iteration {$i}",
            ])->assertOk();
        }

        $this->assertSame(1, CommercialBillingAccountControl::withoutGlobalScopes()->where('business_id', $business->id)->count());
        $control = CommercialBillingAccountControl::withoutGlobalScopes()->where('business_id', $business->id)->first();
        $this->assertSame(3000000, $control->account_limit_minor);
    }

    public function test_account_limit_contract_hardening_presence_noop_and_explicit_null(): void
    {
        $admin = User::factory()->create(['is_superadmin' => true]);
        $business = $this->business('PKR');

        // Initial setup: configure limit = 6,000,000
        $this->actingAs($admin)->patchJson("/api/v1/superadmin/commercial-billing/businesses/{$business->id}/account-limit", [
            'account_limit_minor' => 6000000,
            'reason' => 'Initial setup',
        ])->assertOk();

        $auditCountAfterSetup = CommercialAuditRecord::withoutGlobalScopes()->where('business_id', $business->id)->count();
        $this->assertSame(1, $auditCountAfterSetup);

        // A. PATCH reason only, without account_limit_minor => 422, limit unchanged, zero new audits
        $patchMissing = $this->actingAs($admin)->patchJson("/api/v1/superadmin/commercial-billing/businesses/{$business->id}/account-limit", [
            'reason' => 'Missing account limit field',
        ])->assertStatus(422);

        $this->assertArrayHasKey('account_limit_minor', $patchMissing->json('error.details') ?? []);
        $control = CommercialBillingAccountControl::withoutGlobalScopes()->where('business_id', $business->id)->firstOrFail();
        $this->assertSame(6000000, $control->account_limit_minor, 'Limit must remain unchanged when field is omitted');
        $this->assertSame($auditCountAfterSetup, CommercialAuditRecord::withoutGlobalScopes()->where('business_id', $business->id)->count());

        // C. account_limit_minor = 0 => 422, limit unchanged, no new audit
        $patchZero = $this->actingAs($admin)->patchJson("/api/v1/superadmin/commercial-billing/businesses/{$business->id}/account-limit", [
            'account_limit_minor' => 0,
            'reason' => 'Zero limit attempt',
        ])->assertStatus(422);

        $this->assertArrayHasKey('account_limit_minor', $patchZero->json('error.details') ?? []);
        $control->refresh();
        $this->assertSame(6000000, $control->account_limit_minor);
        $this->assertSame($auditCountAfterSetup, CommercialAuditRecord::withoutGlobalScopes()->where('business_id', $business->id)->count());

        // D. Same configured value submitted again => 422 COMMERCIAL_ACCOUNT_LIMIT_NO_CHANGE, control unchanged, no audit
        $patchSame = $this->actingAs($admin)->patchJson("/api/v1/superadmin/commercial-billing/businesses/{$business->id}/account-limit", [
            'account_limit_minor' => 6000000,
            'reason' => 'Submitting identical value',
        ])->assertStatus(422);

        $this->assertStringContainsString('COMMERCIAL_ACCOUNT_LIMIT_NO_CHANGE', (string) $patchSame->getContent());
        $control->refresh();
        $this->assertSame(6000000, $control->account_limit_minor);
        $this->assertSame($auditCountAfterSetup, CommercialAuditRecord::withoutGlobalScopes()->where('business_id', $business->id)->count());

        // B. Explicit account_limit_minor = null => clears limit, audit action account_limit_cleared
        $patchClear = $this->actingAs($admin)->patchJson("/api/v1/superadmin/commercial-billing/businesses/{$business->id}/account-limit", [
            'account_limit_minor' => null,
            'reason' => 'Explicitly clearing credit facility',
        ])->assertOk();

        $patchClear->assertJsonPath('data.configured', false)
            ->assertJsonPath('data.account_limit', null)
            ->assertJsonPath('data.state', 'not_configured');

        $control->refresh();
        $this->assertNull($control->account_limit_minor);
        $this->assertSame($auditCountAfterSetup + 1, CommercialAuditRecord::withoutGlobalScopes()->where('business_id', $business->id)->count());

        $clearAudit = CommercialAuditRecord::withoutGlobalScopes()
            ->where('business_id', $business->id)
            ->where('action', 'account_limit_cleared')
            ->latest()
            ->firstOrFail();
        $this->assertNull($clearAudit->new_values['account_limit_minor']);
        $this->assertSame('Explicitly clearing credit facility', $clearAudit->reason);

        // E. Already-cleared limit receives explicit null again => 422 COMMERCIAL_ACCOUNT_LIMIT_NO_CHANGE, no audit row
        $patchNullAgain = $this->actingAs($admin)->patchJson("/api/v1/superadmin/commercial-billing/businesses/{$business->id}/account-limit", [
            'account_limit_minor' => null,
            'reason' => 'Clearing already-cleared limit',
        ])->assertStatus(422);

        $this->assertStringContainsString('COMMERCIAL_ACCOUNT_LIMIT_NO_CHANGE', (string) $patchNullAgain->getContent());
        $this->assertSame($auditCountAfterSetup + 1, CommercialAuditRecord::withoutGlobalScopes()->where('business_id', $business->id)->count());
    }

    private function business(string $currency = 'PKR'): Business
    {
        $business = Business::create([
            'name' => 'Test Restaurant '.uniqid(),
            'slug' => 'test-restaurant-'.uniqid(),
            'type' => 'restaurant',
            'phone' => '+923001234567',
            'currency' => $currency,
            'is_active' => true,
            'commercial_billing_status' => 'active',
            'approval_status' => 'approved',
        ]);
        $this->provisionPayPerOrderContract($business);

        return $business;
    }

    private function finalizedStatement(Business $business, int $outstandingMinor, string $currency = 'PKR'): BusinessBillingStatement
    {
        $this->periodOffset++;
        $start = now()->subWeeks($this->periodOffset)->startOfWeek();
        $end = $start->copy()->endOfWeek();

        return BusinessBillingStatement::create([
            'business_id' => $business->id,
            'statement_number' => 'STMT-'.uniqid(),
            'period_start' => $start,
            'period_end' => $end,
            'gross_fee_minor' => $outstandingMinor,
            'adjustments_minor' => 0,
            'final_payable_minor' => $outstandingMinor,
            'settled_minor' => 0,
            'outstanding_minor' => $outstandingMinor,
            'currency' => $currency,
            'statement_status' => BusinessBillingStatement::STATUS_FINALIZED,
            'collection_status' => 'unpaid',
            'finalized_at' => now(),
            'due_at' => now()->addDays(7),
        ]);
    }

    private function customer(Business $business): Customer
    {
        return Customer::create([
            'business_id' => $business->id,
            'name' => 'Test Customer',
            'phone' => '+92300'.rand(1000000, 9999999),
        ]);
    }

    private function chargedEntry(Business $business, int $feeAmountMinor, string $currency = 'PKR'): OrderBillingEntry
    {
        $order = RestaurantOrder::create([
            'business_id' => $business->id,
            'customer_id' => $this->customer($business)->id,
            'order_number' => 'ORD-'.uniqid(),
            'status' => 'completed',
            'total' => '100.00',
            'subtotal' => '100.00',
            'payment_method' => 'cod',
            'payment_status' => 'paid',
            'is_test' => false,
            'placed_at' => now()->subHour(),
            'completed_at' => now(),
        ]);

        return OrderBillingEntry::create([
            'business_id' => $business->id,
            'restaurant_order_id' => $order->id,
            'order_number_snapshot' => $order->order_number,
            'source_snapshot' => 'web',
            'order_value_minor' => 10000,
            'eligible_value_minor' => 10000,
            'fee_amount_minor' => $feeAmountMinor,
            'currency' => $currency,
            'billing_status' => OrderBillingEntry::STATUS_CHARGED,
            'calculated_at' => now(),
        ]);
    }

    private function pendingEntry(Business $business, int $feeAmountMinor, string $currency = 'PKR'): OrderBillingEntry
    {
        $order = RestaurantOrder::create([
            'business_id' => $business->id,
            'customer_id' => $this->customer($business)->id,
            'order_number' => 'ORD-'.uniqid(),
            'status' => 'pending',
            'total' => '100.00',
            'subtotal' => '100.00',
            'payment_method' => 'cod',
            'payment_status' => 'pending',
            'is_test' => false,
            'placed_at' => now(),
        ]);

        return OrderBillingEntry::create([
            'business_id' => $business->id,
            'restaurant_order_id' => $order->id,
            'order_number_snapshot' => $order->order_number,
            'source_snapshot' => 'web',
            'order_value_minor' => 10000,
            'eligible_value_minor' => 10000,
            'fee_amount_minor' => $feeAmountMinor,
            'currency' => $currency,
            'billing_status' => OrderBillingEntry::STATUS_PENDING,
            'calculated_at' => now(),
        ]);
    }

    private function excludedEntry(Business $business, int $feeAmountMinor, string $currency = 'PKR'): OrderBillingEntry
    {
        $order = RestaurantOrder::create([
            'business_id' => $business->id,
            'customer_id' => $this->customer($business)->id,
            'order_number' => 'ORD-'.uniqid(),
            'status' => 'cancelled',
            'total' => '100.00',
            'subtotal' => '100.00',
            'payment_method' => 'cod',
            'payment_status' => 'cancelled',
            'is_test' => false,
            'placed_at' => now(),
        ]);

        return OrderBillingEntry::create([
            'business_id' => $business->id,
            'restaurant_order_id' => $order->id,
            'order_number_snapshot' => $order->order_number,
            'source_snapshot' => 'web',
            'order_value_minor' => 10000,
            'eligible_value_minor' => 10000,
            'fee_amount_minor' => $feeAmountMinor,
            'currency' => $currency,
            'billing_status' => OrderBillingEntry::STATUS_EXCLUDED,
            'exclusion_reason' => 'order_cancelled',
            'calculated_at' => now(),
        ]);
    }
}
