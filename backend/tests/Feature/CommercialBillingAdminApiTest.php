<?php

namespace Tests\Feature;

use App\Domain\CommercialBilling\CommercialOrderBillingService;
use App\Domain\CommercialBilling\CommercialPricingVersionService;
use App\Models\BillingAdjustment;
use App\Models\Business;
use App\Models\BusinessBillingPricingVersion;
use App\Models\Customer;
use App\Models\RestaurantOrder;
use App\Models\RestaurantOrderItem;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CommercialBillingAdminApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_non_superadmin_is_denied_and_status_change_is_audited(): void
    {
        $user = User::factory()->create();
        $business = $this->business('status');
        $this->actingAs($user)->getJson('/api/v1/superadmin/commercial-billing/overview')->assertForbidden();

        $admin = User::factory()->create(['is_superadmin' => true]);
        $this->actingAs($admin)->patchJson('/api/v1/superadmin/commercial-billing/businesses/'.$business->id.'/billing-status', ['status' => 'paused', 'reason' => 'Collections review'])->assertOk()->assertJsonPath('data.status', 'paused');
        $this->assertDatabaseHas('commercial_audit_records', ['business_id' => $business->id, 'action' => 'billing_status_changed', 'reason' => 'Collections review']);
    }

    public function test_pricing_creation_is_versioned_and_overlap_is_rejected(): void
    {
        $admin = User::factory()->create(['is_superadmin' => true]);
        $business = $this->business('pricing');
        $payload = ['effective_from' => now()->addMonth()->toIso8601String(), 'rate_basis_points' => 750, 'billable_sources' => ['web', 'table_qr'], 'eligible_value_components' => ['items', 'delivery'], 'discount_treatment' => 'after_discount', 'currency' => 'PKR'];
        $this->actingAs($admin)->postJson('/api/v1/superadmin/commercial-billing/businesses/'.$business->id.'/pricing-versions', $payload)->assertCreated()->assertJsonPath('data.percent', '7.50%');
        $this->actingAs($admin)->postJson('/api/v1/superadmin/commercial-billing/businesses/'.$business->id.'/pricing-versions', $payload)->assertStatus(422)->assertJsonFragment(['message' => 'COMMERCIAL_PRICING_OVERLAP: Effective pricing periods cannot overlap for a business.']);
    }

    public function test_superadmin_can_change_open_ended_pricing_in_one_request(): void
    {
        $admin = User::factory()->create(['is_superadmin' => true]);
        $business = $this->business('change-pricing');
        $old = $this->pricing($business);
        $effective = now()->addDay()->startOfHour();
        $payload = ['effective_from' => $effective->toIso8601String(), 'rate_basis_points' => 750, 'billable_sources' => ['web', 'table_qr'], 'eligible_value_components' => ['items', 'delivery'], 'discount_treatment' => 'after_discount', 'currency' => 'PKR', 'reason' => 'New commercial terms'];

        $this->actingAs($admin)->postJson('/api/v1/superadmin/commercial-billing/businesses/'.$business->id.'/pricing-versions/supersede', $payload)
            ->assertCreated()->assertJsonPath('data.percent', '7.50%');
        $this->assertSame(1000, $old->fresh()->rate_basis_points);
        $this->assertTrue($old->fresh()->effective_until->equalTo($effective));
        $this->assertDatabaseHas('commercial_audit_records', ['business_id' => $business->id, 'action' => 'pricing_changed', 'reason' => 'New commercial terms']);
    }

    public function test_plan_mutation_remains_disabled(): void
    {
        $admin = User::factory()->create(['is_superadmin' => true]);
        $business = $this->business('locked');
        $this->actingAs($admin)->patchJson('/api/v1/superadmin/plans/fake', ['name' => 'Changed'])->assertStatus(410);
    }

    public function test_pricing_api_hardening_rejects_unsupported_configurations(): void
    {
        $admin = User::factory()->create(['is_superadmin' => true]);
        $business = $this->business('pricing-hardening');

        $basePayload = [
            'effective_from' => now()->addMonth()->toIso8601String(),
            'rate_basis_points' => 750,
            'billable_sources' => ['web'],
            'eligible_value_components' => ['items', 'delivery'],
            'discount_treatment' => 'after_discount',
            'currency' => 'PKR',
        ];

        // 1. Invalid combination: total + delivery (causes double counting)
        $this->actingAs($admin)->postJson("/api/v1/superadmin/commercial-billing/businesses/{$business->id}/pricing-versions", array_merge($basePayload, [
            'eligible_value_components' => ['total', 'delivery'],
        ]))->assertStatus(422);

        // 2. Invalid combination: total + items
        $this->actingAs($admin)->postJson("/api/v1/superadmin/commercial-billing/businesses/{$business->id}/pricing-versions", array_merge($basePayload, [
            'eligible_value_components' => ['total', 'items'],
        ]))->assertStatus(422);

        // 3. Unsupported billing_model
        $this->actingAs($admin)->postJson("/api/v1/superadmin/commercial-billing/businesses/{$business->id}/pricing-versions", array_merge($basePayload, [
            'billing_model' => 'fixed_flat',
        ]))->assertStatus(422);

        // 4. Unsupported charge_trigger
        $this->actingAs($admin)->postJson("/api/v1/superadmin/commercial-billing/businesses/{$business->id}/pricing-versions", array_merge($basePayload, [
            'charge_trigger' => 'order_placed',
        ]))->assertStatus(422);

        // 5. Unsupported billing_cycle
        $this->actingAs($admin)->postJson("/api/v1/superadmin/commercial-billing/businesses/{$business->id}/pricing-versions", array_merge($basePayload, [
            'billing_cycle' => 'annual',
        ]))->assertStatus(422);

        // 6. Valid canonical combination: ['total'] only
        $this->actingAs($admin)->postJson("/api/v1/superadmin/commercial-billing/businesses/{$business->id}/pricing-versions", array_merge($basePayload, [
            'eligible_value_components' => ['total'],
            'billing_model' => 'percentage',
            'charge_trigger' => 'completed',
            'billing_cycle' => 'per_order',
        ]))->assertCreated()->assertJsonPath('data.percent', '7.50%');
    }

    private function business(string $suffix): Business
    {
        return Business::create(['name' => 'Admin '.$suffix.' '.uniqid(), 'slug' => 'admin-'.$suffix.'-'.uniqid(), 'type' => 'restaurant', 'phone' => '+923001234567', 'currency' => 'PKR', 'is_active' => true, 'approval_status' => 'approved']);
    }

    private function pricing(Business $business): BusinessBillingPricingVersion
    {
        return app(CommercialPricingVersionService::class)->create($business->id, ['rate_basis_points' => 1000, 'billable_sources' => ['web', 'table_qr'], 'eligible_value_components' => ['items', 'delivery'], 'discount_treatment' => 'after_discount', 'currency' => 'PKR', 'effective_from' => now()->subDay()]);
    }
}
