<?php

namespace Tests\Feature;

use App\Domain\Billing\BillingContractService;
use App\Models\Business;
use App\Models\BusinessBillingContract;
use App\Models\BusinessBillingPricingVersion;
use App\Models\BusinessMember;
use App\Models\Subscription;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class BusinessBillingProvisioningTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Carbon $activationAt;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\PlanSeeder::class);
        $this->admin = User::factory()->create(['is_superadmin' => true]);
        $this->activationAt = Carbon::parse('2026-10-07 12:34:56 UTC');
        Carbon::setTestNow($this->activationAt);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_approval_requires_explicit_billing_model(): void
    {
        $business = $this->pendingBusiness('missing-model');

        $this->actingAs($this->admin)
            ->postJson("/api/v1/superadmin/businesses/{$business->id}/approve")
            ->assertUnprocessable()
            ->assertJsonPath('error.code', 'VALIDATION_ERROR')
            ->assertJsonStructure(['error' => ['details' => ['billing_model']]]);

        $this->assertPendingWithoutContract($business);
    }

    public function test_pay_per_order_approval_creates_canonical_contract_and_preserves_legacy_lifecycle(): void
    {
        $business = $this->pendingBusiness('ppo-approval', true);

        $this->actingAs($this->admin)
            ->postJson("/api/v1/superadmin/businesses/{$business->id}/approve", [
                'billing_model' => BusinessBillingContract::MODEL_PAY_PER_ORDER,
                'plan_id' => 'business',
                'trial_days' => 3,
            ])
            ->assertOk()
            ->assertJsonPath('data.billing_model', BusinessBillingContract::MODEL_PAY_PER_ORDER)
            ->assertJsonPath('data.approval_status', 'approved')
            ->assertJsonPath('data.is_active', true);

        $contract = BusinessBillingContract::withoutGlobalScopes()->where('business_id', $business->id)->sole();
        $this->assertSame(BusinessBillingContract::MODEL_PAY_PER_ORDER, $contract->billing_model);
        $this->assertTrue($contract->effective_from->equalTo($this->activationAt));
        $this->assertSame($this->admin->id, $contract->created_by);
        $this->assertSame('Initial billing model provisioned during SuperAdmin approval', $contract->reason);

        $business->refresh();
        $this->assertSame('approved', $business->approval_status);
        $this->assertTrue($business->is_active);
        $this->assertTrue($business->trial_ends_at->equalTo($this->activationAt->copy()->addDays(3)));
        $this->assertTrue((bool) $business->users()->first()->email_verified_at);
        $this->assertDatabaseHas('subscriptions', [
            'business_id' => $business->id,
            'status' => 'trialing',
            'amount' => 0,
        ]);
    }

    public function test_monthly_approval_requires_a_stored_monthly_plan_selection_without_financial_side_effects(): void
    {
        $business = $this->pendingBusiness('monthly-rejected');

        $this->actingAs($this->admin)
            ->postJson("/api/v1/superadmin/businesses/{$business->id}/approve", [
                'billing_model' => BusinessBillingContract::MODEL_MONTHLY_SUBSCRIPTION,
            ])
            ->assertUnprocessable()
            ->assertJsonPath('error.code', 'MONTHLY_PLAN_SELECTION_REQUIRED');

        $this->assertPendingWithoutContract($business);
        $this->assertSame(0, Subscription::where('business_id', $business->id)->count());
        $this->assertSame(0, BusinessBillingPricingVersion::withoutGlobalScopes()->where('business_id', $business->id)->count());
    }

    public function test_invalid_billing_models_are_rejected(): void
    {
        foreach (['pro', 'percentage', 'weekly', 'random'] as $index => $billingModel) {
            $business = $this->pendingBusiness('invalid-'.$index);

            $this->actingAs($this->admin)
                ->postJson("/api/v1/superadmin/businesses/{$business->id}/approve", [
                    'billing_model' => $billingModel,
                ])
                ->assertUnprocessable()
                ->assertJsonPath('error.code', 'VALIDATION_ERROR')
                ->assertJsonStructure(['error' => ['details' => ['billing_model']]]);

            $this->assertPendingWithoutContract($business);
        }
    }

    public function test_approval_retry_reuses_contract_without_resetting_trial(): void
    {
        $business = $this->pendingBusiness('retry');
        $payload = ['billing_model' => BusinessBillingContract::MODEL_PAY_PER_ORDER, 'trial_days' => 3];

        $this->actingAs($this->admin)
            ->postJson("/api/v1/superadmin/businesses/{$business->id}/approve", $payload)
            ->assertOk();
        $trialEndsAt = $business->fresh()->trial_ends_at;

        Carbon::setTestNow($this->activationAt->copy()->addHour());
        $this->actingAs($this->admin)
            ->postJson("/api/v1/superadmin/businesses/{$business->id}/approve", $payload)
            ->assertOk();

        $this->assertSame(1, BusinessBillingContract::withoutGlobalScopes()->where('business_id', $business->id)->count());
        $this->assertTrue($business->fresh()->trial_ends_at->equalTo($trialEndsAt));
    }

    public function test_conflicting_existing_contract_blocks_approval_without_overwrite(): void
    {
        $business = $this->pendingBusiness('conflict');
        $existing = $this->contracts()->create(
            $business->id,
            BusinessBillingContract::MODEL_MONTHLY_SUBSCRIPTION,
            $this->activationAt->copy()->subDay(),
            'Legitimate pre-provisioned monthly contract',
            null,
            $this->admin->id,
        );

        $this->actingAs($this->admin)
            ->postJson("/api/v1/superadmin/businesses/{$business->id}/approve", [
                'billing_model' => BusinessBillingContract::MODEL_PAY_PER_ORDER,
            ])
            ->assertConflict()
            ->assertJsonPath('error.code', 'BILLING_CONTRACT_CONFLICT');

        $this->assertPendingWithoutContract($business, 1);
        $this->assertSame($existing->id, BusinessBillingContract::withoutGlobalScopes()->where('business_id', $business->id)->sole()->id);
    }

    public function test_matching_preprovisioned_contract_is_reused(): void
    {
        $business = $this->pendingBusiness('matching');
        $existing = $this->contracts()->create(
            $business->id,
            BusinessBillingContract::MODEL_PAY_PER_ORDER,
            $this->activationAt->copy()->subDay(),
            'Legitimate pre-provisioned PPO contract',
            null,
            $this->admin->id,
        );

        $this->actingAs($this->admin)
            ->postJson("/api/v1/superadmin/businesses/{$business->id}/approve", [
                'billing_model' => BusinessBillingContract::MODEL_PAY_PER_ORDER,
            ])
            ->assertOk();

        $this->assertSame(1, BusinessBillingContract::withoutGlobalScopes()->where('business_id', $business->id)->count());
        $this->assertSame($existing->id, BusinessBillingContract::withoutGlobalScopes()->where('business_id', $business->id)->sole()->id);
        $this->assertTrue($business->fresh()->is_active);
    }

    public function test_immediate_creation_requires_explicit_billing_model(): void
    {
        $payload = $this->directCreationPayload('direct-missing');

        $this->actingAs($this->admin)
            ->postJson('/api/v1/superadmin/businesses', $payload)
            ->assertUnprocessable()
            ->assertJsonPath('error.code', 'VALIDATION_ERROR')
            ->assertJsonStructure(['error' => ['details' => ['billing_model']]]);

        $this->assertDatabaseMissing('users', ['email' => $payload['email']]);
        $this->assertDatabaseMissing('businesses', ['name' => $payload['business_name']]);
    }

    public function test_immediate_pay_per_order_creation_is_atomic_with_contract_and_legacy_trial(): void
    {
        $payload = $this->directCreationPayload('direct-ppo') + [
            'billing_model' => BusinessBillingContract::MODEL_PAY_PER_ORDER,
        ];

        $response = $this->actingAs($this->admin)
            ->postJson('/api/v1/superadmin/businesses', $payload)
            ->assertCreated()
            ->assertJsonPath('data.approval_status', 'approved')
            ->assertJsonPath('data.is_active', true);

        $business = Business::findOrFail($response->json('data.id'));
        $contract = BusinessBillingContract::withoutGlobalScopes()->where('business_id', $business->id)->sole();
        $this->assertTrue($business->is_active);
        $this->assertTrue($contract->effective_from->equalTo($this->activationAt));
        $this->assertSame($this->admin->id, $contract->created_by);
        $this->assertSame('Initial billing model provisioned during SuperAdmin direct activation', $contract->reason);
        $this->assertSame(1, Subscription::where('business_id', $business->id)->count());
    }

    public function test_immediate_monthly_creation_is_rejected_before_any_records_are_created(): void
    {
        $payload = $this->directCreationPayload('direct-monthly') + [
            'billing_model' => BusinessBillingContract::MODEL_MONTHLY_SUBSCRIPTION,
        ];

        $this->actingAs($this->admin)
            ->postJson('/api/v1/superadmin/businesses', $payload)
            ->assertUnprocessable()
            ->assertJsonPath('error.code', 'MONTHLY_BILLING_NOT_READY');

        $this->assertDatabaseMissing('users', ['email' => $payload['email']]);
        $this->assertDatabaseMissing('businesses', ['name' => $payload['business_name']]);
        $this->assertSame(0, BusinessBillingContract::withoutGlobalScopes()->count());
    }

    public function test_pending_direct_creation_needs_no_contract(): void
    {
        $payload = $this->directCreationPayload('direct-pending');
        $payload['activate_immediately'] = false;

        $response = $this->actingAs($this->admin)
            ->postJson('/api/v1/superadmin/businesses', $payload)
            ->assertCreated()
            ->assertJsonPath('data.approval_status', 'pending')
            ->assertJsonPath('data.is_active', false);

        $business = Business::findOrFail($response->json('data.id'));
        $this->assertSame(0, BusinessBillingContract::withoutGlobalScopes()->where('business_id', $business->id)->count());
        $this->assertSame(0, Subscription::where('business_id', $business->id)->count());
    }

    public function test_later_approval_failure_rolls_back_new_contract_and_lifecycle_changes(): void
    {
        $business = $this->pendingBusiness('rollback');
        DB::table('plans')->delete();

        $this->actingAs($this->admin)
            ->postJson("/api/v1/superadmin/businesses/{$business->id}/approve", [
                'billing_model' => BusinessBillingContract::MODEL_PAY_PER_ORDER,
            ])
            ->assertServerError();

        $this->assertPendingWithoutContract($business);
        $this->assertSame(0, Subscription::where('business_id', $business->id)->count());
    }

    private function pendingBusiness(string $suffix, bool $withOwner = false): Business
    {
        $business = Business::create([
            'name' => 'Pending '.$suffix,
            'slug' => 'pending-'.$suffix,
            'type' => 'restaurant',
            'currency' => 'PKR',
            'is_active' => false,
            'approval_status' => 'pending',
            'requested_plan' => 'business',
        ]);

        if ($withOwner) {
            $owner = User::factory()->create(['email_verified_at' => null]);
            BusinessMember::create([
                'business_id' => $business->id,
                'user_id' => $owner->id,
                'role' => 'owner',
                'is_active' => true,
            ]);
        }

        return $business;
    }

    /** @return array<string, mixed> */
    private function directCreationPayload(string $suffix): array
    {
        return [
            'name' => 'Owner '.$suffix,
            'email' => $suffix.'@example.test',
            'password' => 'Password123!',
            'business_name' => 'Business '.$suffix,
            'business_type' => 'restaurant',
            'plan_id' => 'business',
            'activate_immediately' => true,
        ];
    }

    private function contracts(): BillingContractService
    {
        return app(BillingContractService::class);
    }

    private function assertPendingWithoutContract(Business $business, int $expectedContracts = 0): void
    {
        $business->refresh();
        $this->assertSame('pending', $business->approval_status);
        $this->assertFalse($business->is_active);
        $this->assertSame(
            $expectedContracts,
            BusinessBillingContract::withoutGlobalScopes()->where('business_id', $business->id)->count(),
        );
    }
}
