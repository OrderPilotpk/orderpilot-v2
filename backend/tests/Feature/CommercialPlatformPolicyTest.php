<?php

namespace Tests\Feature;

use App\Domain\CommercialBilling\CommercialPlatformPolicyService;
use App\Domain\CommercialBilling\CommercialPricingVersionService;
use App\Domain\CommercialBilling\CommercialStatementService;
use App\Models\Business;
use App\Models\BusinessBillingPricingVersion;
use App\Models\CommercialBillingPlatformSetting;
use App\Models\CommercialPlatformPolicyAudit;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class CommercialPlatformPolicyTest extends TestCase
{
    use RefreshDatabase;

    public function test_get_policy_returns_unconfigured_defaults_without_fabricating_values(): void
    {
        $admin = User::factory()->create(['is_superadmin' => true]);

        $response = $this->actingAs($admin)
            ->getJson('/api/v1/superadmin/commercial-billing/setup/policy')
            ->assertOk();

        // Must not fabricate any pricing choices
        $response->assertJsonPath('data.pricing_template.configured', false);
        $response->assertJsonPath('data.pricing_template.rate_percent', null);
        $response->assertJsonPath('data.pricing_template.rate_basis_points', null);
        $response->assertJsonPath('data.pricing_template.billable_sources', []);
        $response->assertJsonPath('data.pricing_template.eligible_components', []);
        $response->assertJsonPath('data.pricing_template.discount_treatment', null);

        // Authoritative weekly schedule is read-only V1
        $response->assertJsonPath('data.billing_schedule.frequency', 'weekly');
        $response->assertJsonPath('data.billing_schedule.week_start', 'monday');
        $response->assertJsonPath('data.billing_schedule.semantics', 'business_local_closed_week');
        $response->assertJsonPath('data.billing_schedule.editable', false);

        // Fallbacks
        $response->assertJsonPath('data.payment_terms_days', 7);
        $response->assertJsonPath('data.pdf_generation_enabled', false);
    }

    public function test_incomplete_pricing_template_remains_unconfigured(): void
    {
        $admin = User::factory()->create(['is_superadmin' => true]);

        // Step 1: Set only rate
        $res1 = $this->actingAs($admin)
            ->patchJson('/api/v1/superadmin/commercial-billing/setup/policy', [
                'reason' => 'Drafting rate only',
                'default_rate_basis_points' => 250,
            ])
            ->assertOk();

        $res1->assertJsonPath('data.pricing_template.configured', false);
        $res1->assertJsonPath('data.pricing_template.rate_percent', '2.50%');
        $res1->assertJsonPath('data.pricing_template.rate_basis_points', 250);
        $res1->assertJsonPath('data.pricing_template.billable_sources', []);
        $res1->assertJsonPath('data.pricing_template.eligible_components', []);
        $res1->assertJsonPath('data.pricing_template.discount_treatment', null);

        // Step 2: Add billable sources and components, still missing discount treatment
        $res2 = $this->actingAs($admin)
            ->patchJson('/api/v1/superadmin/commercial-billing/setup/policy', [
                'reason' => 'Adding sources and components',
                'default_billable_sources' => ['whatsapp_ai', 'web'],
                'default_eligible_components' => ['items'],
            ])
            ->assertOk();

        $res2->assertJsonPath('data.pricing_template.configured', false);
        $res2->assertJsonPath('data.pricing_template.discount_treatment', null);

        // Step 3: Complete the template with discount treatment
        $res3 = $this->actingAs($admin)
            ->patchJson('/api/v1/superadmin/commercial-billing/setup/policy', [
                'reason' => 'Completing pricing policy configuration',
                'default_discount_treatment' => 'after_discount',
            ])
            ->assertOk();

        $res3->assertJsonPath('data.pricing_template.configured', true);
        $res3->assertJsonPath('data.pricing_template.discount_treatment', 'after_discount');
    }

    public function test_payment_terms_falls_back_when_no_db_setting_exists(): void
    {
        CommercialBillingPlatformSetting::query()->delete();

        $service = app(CommercialPlatformPolicyService::class);
        $this->assertSame(7, $service->getPaymentTermsDays());

        config(['commercial_billing.payment_terms_days' => 14]);
        $this->assertSame(14, $service->getPaymentTermsDays());
    }

    public function test_patch_updates_policy_and_records_audit(): void
    {
        $admin = User::factory()->create(['is_superadmin' => true]);

        $payload = [
            'reason' => 'Annual commercial policy review',
            'default_rate_basis_points' => 350,
            'default_billable_sources' => ['whatsapp_ai', 'web'],
            'default_eligible_components' => ['items'],
            'default_discount_treatment' => 'before_discount',
            'payment_terms_days' => 10,
            'pdf_generation_enabled' => true,
        ];

        $response = $this->actingAs($admin)
            ->patchJson('/api/v1/superadmin/commercial-billing/setup/policy', $payload)
            ->assertOk();

        $response->assertJsonPath('data.pricing_template.configured', true);
        $response->assertJsonPath('data.pricing_template.rate_percent', '3.50%');
        $response->assertJsonPath('data.pricing_template.rate_basis_points', 350);
        $response->assertJsonPath('data.pricing_template.billable_sources', ['whatsapp_ai', 'web']);
        $response->assertJsonPath('data.pricing_template.eligible_components', ['items']);
        $response->assertJsonPath('data.pricing_template.discount_treatment', 'before_discount');
        $response->assertJsonPath('data.payment_terms_days', 10);
        $response->assertJsonPath('data.pdf_generation_enabled', true);

        // Verify DB persistence
        $setting = CommercialBillingPlatformSetting::find(CommercialBillingPlatformSetting::SINGLETON_ID);
        $this->assertNotNull($setting);
        $this->assertSame(350, $setting->default_rate_basis_points);
        $this->assertSame(['whatsapp_ai', 'web'], $setting->default_billable_sources);
        $this->assertSame(['items'], $setting->default_eligible_components);
        $this->assertSame('before_discount', $setting->default_discount_treatment);
        $this->assertSame(10, $setting->payment_terms_days);
        $this->assertTrue($setting->pdf_generation_enabled);

        // Verify Audit record
        $audit = CommercialPlatformPolicyAudit::latest('created_at')->first();
        $this->assertNotNull($audit);
        $this->assertSame('policy_updated', $audit->action);
        $this->assertSame('Annual commercial policy review', $audit->reason);
        $this->assertSame($admin->id, $audit->actor_id);
        $this->assertNull($audit->old_values['default_rate_basis_points']);
        $this->assertSame(350, $audit->new_values['default_rate_basis_points']);
        $this->assertNull($audit->old_values['default_billable_sources']);
        $this->assertSame(['whatsapp_ai', 'web'], $audit->new_values['default_billable_sources']);
        $this->assertNull($audit->old_values['default_eligible_components']);
        $this->assertSame(['items'], $audit->new_values['default_eligible_components']);
        $this->assertNull($audit->old_values['default_discount_treatment']);
        $this->assertSame('before_discount', $audit->new_values['default_discount_treatment']);
        $this->assertNull($audit->old_values['payment_terms_days']);
        $this->assertSame(10, $audit->new_values['payment_terms_days']);
        $this->assertFalse($audit->old_values['pdf_generation_enabled']);
        $this->assertTrue($audit->new_values['pdf_generation_enabled']);
    }

    public function test_pdf_toggle_persists_independently(): void
    {
        $admin = User::factory()->create(['is_superadmin' => true]);

        // Toggle ON
        $this->actingAs($admin)
            ->patchJson('/api/v1/superadmin/commercial-billing/setup/policy', [
                'reason' => 'Enable statement PDFs for finalized bills',
                'pdf_generation_enabled' => true,
            ])
            ->assertOk()
            ->assertJsonPath('data.pdf_generation_enabled', true);

        // Subsequent GET confirms persistence
        $this->actingAs($admin)
            ->getJson('/api/v1/superadmin/commercial-billing/setup/policy')
            ->assertOk()
            ->assertJsonPath('data.pdf_generation_enabled', true);

        // Toggle OFF
        $this->actingAs($admin)
            ->patchJson('/api/v1/superadmin/commercial-billing/setup/policy', [
                'reason' => 'Disable statement PDFs',
                'pdf_generation_enabled' => false,
            ])
            ->assertOk()
            ->assertJsonPath('data.pdf_generation_enabled', false);

        // Subsequent GET confirms persistence
        $this->actingAs($admin)
            ->getJson('/api/v1/superadmin/commercial-billing/setup/policy')
            ->assertOk()
            ->assertJsonPath('data.pdf_generation_enabled', false);
    }

    public function test_reason_is_required_for_patch(): void
    {
        $admin = User::factory()->create(['is_superadmin' => true]);

        $res1 = $this->actingAs($admin)
            ->patchJson('/api/v1/superadmin/commercial-billing/setup/policy', [
                'payment_terms_days' => 14,
            ])
            ->assertStatus(422);

        $res1->assertJsonPath('error.code', 'VALIDATION_ERROR');
        $this->assertArrayHasKey('reason', $res1->json('error.details'));

        $res2 = $this->actingAs($admin)
            ->patchJson('/api/v1/superadmin/commercial-billing/setup/policy', [
                'reason' => '   ',
                'payment_terms_days' => 14,
            ])
            ->assertStatus(422);

        $res2->assertJsonPath('error.code', 'VALIDATION_ERROR');
        $this->assertArrayHasKey('reason', $res2->json('error.details'));
    }

    public function test_invalid_rate_is_rejected(): void
    {
        $admin = User::factory()->create(['is_superadmin' => true]);

        $res1 = $this->actingAs($admin)
            ->patchJson('/api/v1/superadmin/commercial-billing/setup/policy', [
                'reason' => 'Testing rate bounds',
                'default_rate_basis_points' => 10001,
            ])
            ->assertStatus(422);

        $res1->assertJsonPath('error.code', 'VALIDATION_ERROR');
        $this->assertArrayHasKey('default_rate_basis_points', $res1->json('error.details'));

        $res2 = $this->actingAs($admin)
            ->patchJson('/api/v1/superadmin/commercial-billing/setup/policy', [
                'reason' => 'Testing negative rate',
                'default_rate_basis_points' => -5,
            ])
            ->assertStatus(422);

        $res2->assertJsonPath('error.code', 'VALIDATION_ERROR');
        $this->assertArrayHasKey('default_rate_basis_points', $res2->json('error.details'));
    }

    public function test_invalid_eligible_components_rejected(): void
    {
        $admin = User::factory()->create(['is_superadmin' => true]);

        // total cannot coexist with items or delivery
        $res1 = $this->actingAs($admin)
            ->patchJson('/api/v1/superadmin/commercial-billing/setup/policy', [
                'reason' => 'Testing invalid total combo',
                'default_eligible_components' => ['items', 'total'],
            ])
            ->assertStatus(422);

        $this->assertStringContainsString('Total cannot be combined', $res1->json('message') ?? $res1->json('errors.default_eligible_components.0') ?? '');

        // unsupported component
        $res2 = $this->actingAs($admin)
            ->patchJson('/api/v1/superadmin/commercial-billing/setup/policy', [
                'reason' => 'Testing unknown component',
                'default_eligible_components' => ['tax'],
            ])
            ->assertStatus(422);

        $res2->assertJsonPath('error.code', 'VALIDATION_ERROR');
        $this->assertArrayHasKey('default_eligible_components.0', $res2->json('error.details'));
    }

    public function test_invalid_payment_terms_rejected(): void
    {
        $admin = User::factory()->create(['is_superadmin' => true]);

        $res1 = $this->actingAs($admin)
            ->patchJson('/api/v1/superadmin/commercial-billing/setup/policy', [
                'reason' => 'Testing terms lower bound',
                'payment_terms_days' => 0,
            ])
            ->assertStatus(422);

        $res1->assertJsonPath('error.code', 'VALIDATION_ERROR');
        $this->assertArrayHasKey('payment_terms_days', $res1->json('error.details'));

        $res2 = $this->actingAs($admin)
            ->patchJson('/api/v1/superadmin/commercial-billing/setup/policy', [
                'reason' => 'Testing terms upper bound',
                'payment_terms_days' => 31,
            ])
            ->assertStatus(422);

        $res2->assertJsonPath('error.code', 'VALIDATION_ERROR');
        $this->assertArrayHasKey('payment_terms_days', $res2->json('error.details'));
    }

    public function test_weekly_schedule_cannot_be_mutated(): void
    {
        $admin = User::factory()->create(['is_superadmin' => true]);

        $this->actingAs($admin)
            ->patchJson('/api/v1/superadmin/commercial-billing/setup/policy', [
                'reason' => 'Attempting to change schedule',
                'frequency' => 'monthly',
            ])
            ->assertStatus(422)
            ->assertJsonPath('message', "Field 'frequency' is a read-only V1 policy invariant and cannot be modified.");

        $this->actingAs($admin)
            ->patchJson('/api/v1/superadmin/commercial-billing/setup/policy', [
                'reason' => 'Attempting to change week start',
                'week_start' => 'sunday',
            ])
            ->assertStatus(422)
            ->assertJsonPath('message', "Field 'week_start' is a read-only V1 policy invariant and cannot be modified.");

        $this->actingAs($admin)
            ->patchJson('/api/v1/superadmin/commercial-billing/setup/policy', [
                'reason' => 'Attempting to change billing model',
                'billing_model' => 'fixed',
            ])
            ->assertStatus(422)
            ->assertJsonPath('message', "Field 'billing_model' is a read-only V1 policy invariant and cannot be modified.");
    }

    public function test_existing_restaurant_pricing_versions_remain_unchanged(): void
    {
        $admin = User::factory()->create(['is_superadmin' => true]);
        $business = Business::create([
            'name' => 'Pricing Isolation Test',
            'slug' => 'pricing-iso-'.Str::random(6),
            'currency' => 'PKR',
            'commercial_billing_status' => 'active',
        ]);

        $pricingService = app(CommercialPricingVersionService::class);
        $version = $pricingService->create($business->id, [
            'effective_from' => '2026-01-01',
            'rate_basis_points' => 500,
            'billable_sources' => ['whatsapp_ai'],
            'eligible_value_components' => ['items'],
            'discount_treatment' => 'after_discount',
            'currency' => 'PKR',
        ]);

        // Now update platform policy
        $this->actingAs($admin)
            ->patchJson('/api/v1/superadmin/commercial-billing/setup/policy', [
                'reason' => 'Platform wide change',
                'default_rate_basis_points' => 200,
            ])
            ->assertOk();

        // Restaurant pricing version must remain 500 basis points
        $freshVersion = BusinessBillingPricingVersion::find($version->id);
        $this->assertSame(500, $freshVersion->rate_basis_points);
        $this->assertSame(['whatsapp_ai'], $freshVersion->billable_sources);
    }

    public function test_existing_finalized_due_at_remains_unchanged_and_future_uses_new_terms(): void
    {
        $admin = User::factory()->create(['is_superadmin' => true]);
        $business = Business::create([
            'name' => 'Terms Test Business',
            'slug' => 'terms-test-'.Str::random(6),
            'currency' => 'PKR',
            'commercial_billing_status' => 'active',
        ]);
        $this->provisionPayPerOrderContract($business, now()->subYears(2));

        app(CommercialPricingVersionService::class)->create($business->id, [
            'effective_from' => '2026-01-01',
            'rate_basis_points' => 500,
            'billable_sources' => ['whatsapp_ai', 'web'],
            'eligible_value_components' => ['items'],
            'discount_treatment' => 'after_discount',
            'currency' => 'PKR',
        ]);

        $statements = app(CommercialStatementService::class);
        $start = Carbon::parse('2026-10-05 00:00:00');
        $end = Carbon::parse('2026-10-12 00:00:00');

        // Statement 1: Finalized under 7-day terms
        $draft1 = $statements->generateDraft($business->id, $start, $end);
        $finalized1 = $statements->finalize($draft1);
        $expectedDue1 = $end->copy()->addDays(7);
        $this->assertSame($expectedDue1->toIso8601String(), $finalized1->due_at->toIso8601String());

        // Update platform policy payment terms to 15 days
        $this->actingAs($admin)
            ->patchJson('/api/v1/superadmin/commercial-billing/setup/policy', [
                'reason' => 'Extended payment window to 15 days',
                'payment_terms_days' => 15,
            ])
            ->assertOk();

        // Statement 1 due_at must NOT change
        $this->assertSame($expectedDue1->toIso8601String(), $finalized1->fresh()->due_at->toIso8601String());

        // Statement 2: Finalized under updated 15-day terms
        $start2 = Carbon::parse('2026-10-12 00:00:00');
        $end2 = Carbon::parse('2026-10-19 00:00:00');
        $draft2 = $statements->generateDraft($business->id, $start2, $end2);
        $finalized2 = $statements->finalize($draft2);
        $expectedDue2 = $end2->copy()->addDays(15);
        $this->assertSame($expectedDue2->toIso8601String(), $finalized2->due_at->toIso8601String());
    }

    public function test_payment_terms_reset_to_null_falls_back_to_config_and_preserves_finalized_statements(): void
    {
        $admin = User::factory()->create(['is_superadmin' => true]);
        $business = Business::create([
            'name' => 'Reset Terms Business',
            'slug' => 'reset-terms-'.Str::random(6),
            'currency' => 'PKR',
            'commercial_billing_status' => 'active',
        ]);
        $this->provisionPayPerOrderContract($business, now()->subYears(2));

        app(CommercialPricingVersionService::class)->create($business->id, [
            'effective_from' => '2026-01-01',
            'rate_basis_points' => 500,
            'billable_sources' => ['whatsapp_ai'],
            'eligible_value_components' => ['items'],
            'discount_treatment' => 'after_discount',
            'currency' => 'PKR',
        ]);

        // 1. Set payment_terms_days = 15
        $this->actingAs($admin)
            ->patchJson('/api/v1/superadmin/commercial-billing/setup/policy', [
                'reason' => 'Set terms to 15 days',
                'payment_terms_days' => 15,
            ])
            ->assertOk();

        // 2. GET returns 15
        $this->actingAs($admin)
            ->getJson('/api/v1/superadmin/commercial-billing/setup/policy')
            ->assertOk()
            ->assertJsonPath('data.payment_terms_days', 15);

        // Finalize statement under 15-day terms
        $statements = app(CommercialStatementService::class);
        $start = Carbon::parse('2026-10-05 00:00:00');
        $end = Carbon::parse('2026-10-12 00:00:00');
        $draft = $statements->generateDraft($business->id, $start, $end);
        $finalized = $statements->finalize($draft);
        $expectedDue = $end->copy()->addDays(15);
        $this->assertSame($expectedDue->toIso8601String(), $finalized->due_at->toIso8601String());

        // 3. PATCH payment_terms_days = null (reset to default config fallback)
        $this->actingAs($admin)
            ->patchJson('/api/v1/superadmin/commercial-billing/setup/policy', [
                'reason' => 'Reset payment terms to platform default',
                'payment_terms_days' => null,
            ])
            ->assertOk();

        // 4. GET returns config fallback (7)
        $this->actingAs($admin)
            ->getJson('/api/v1/superadmin/commercial-billing/setup/policy')
            ->assertOk()
            ->assertJsonPath('data.payment_terms_days', 7);

        // 5. Existing finalized statement due_at remains unchanged
        $this->assertSame($expectedDue->toIso8601String(), $finalized->fresh()->due_at->toIso8601String());
    }

    public function test_pricing_template_reset_to_null_unconfigures_template_without_affecting_restaurant_pricing(): void
    {
        $admin = User::factory()->create(['is_superadmin' => true]);
        $business = Business::create([
            'name' => 'Reset Template Business',
            'slug' => 'reset-tmpl-'.Str::random(6),
            'currency' => 'PKR',
            'commercial_billing_status' => 'active',
        ]);

        $version = app(CommercialPricingVersionService::class)->create($business->id, [
            'effective_from' => '2026-01-01',
            'rate_basis_points' => 450,
            'billable_sources' => ['whatsapp_ai', 'web'],
            'eligible_value_components' => ['items'],
            'discount_treatment' => 'before_discount',
            'currency' => 'PKR',
        ]);

        // 1. Configure complete template
        $res1 = $this->actingAs($admin)
            ->patchJson('/api/v1/superadmin/commercial-billing/setup/policy', [
                'reason' => 'Configuring full template',
                'default_rate_basis_points' => 300,
                'default_billable_sources' => ['whatsapp_ai', 'table_qr'],
                'default_eligible_components' => ['items', 'delivery'],
                'default_discount_treatment' => 'after_discount',
            ])
            ->assertOk();

        // 2. Assert configured = true
        $res1->assertJsonPath('data.pricing_template.configured', true);
        $res1->assertJsonPath('data.pricing_template.rate_percent', '3.00%');

        // 3. PATCH one required pricing field (default_discount_treatment) to null
        $res2 = $this->actingAs($admin)
            ->patchJson('/api/v1/superadmin/commercial-billing/setup/policy', [
                'reason' => 'Reset discount treatment to null',
                'default_discount_treatment' => null,
            ])
            ->assertOk();

        // 4. Assert configured = false, discount_treatment = null, but other fields remain stored
        $res2->assertJsonPath('data.pricing_template.configured', false);
        $res2->assertJsonPath('data.pricing_template.discount_treatment', null);
        $res2->assertJsonPath('data.pricing_template.rate_percent', '3.00%');
        $res2->assertJsonPath('data.pricing_template.billable_sources', ['whatsapp_ai', 'table_qr']);
        $res2->assertJsonPath('data.pricing_template.eligible_components', ['items', 'delivery']);

        // 5. Confirm no existing restaurant pricing record changed
        $freshVersion = BusinessBillingPricingVersion::find($version->id);
        $this->assertSame(450, $freshVersion->rate_basis_points);
        $this->assertSame('before_discount', $freshVersion->discount_treatment);

        // Also test resetting billable_sources and components to null
        $res3 = $this->actingAs($admin)
            ->patchJson('/api/v1/superadmin/commercial-billing/setup/policy', [
                'reason' => 'Reset billable sources and components to null',
                'default_billable_sources' => null,
                'default_eligible_components' => null,
            ])
            ->assertOk();

        $res3->assertJsonPath('data.pricing_template.configured', false);
        $res3->assertJsonPath('data.pricing_template.billable_sources', []);
        $res3->assertJsonPath('data.pricing_template.eligible_components', []);
    }

    public function test_empty_mutation_without_mutable_fields_is_rejected_without_creating_audit(): void
    {
        $admin = User::factory()->create(['is_superadmin' => true]);
        $initialAuditCount = CommercialPlatformPolicyAudit::count();

        $response = $this->actingAs($admin)
            ->patchJson('/api/v1/superadmin/commercial-billing/setup/policy', [
                'reason' => 'Updating nothing at all',
            ])
            ->assertStatus(422);

        $response->assertJsonPath('message', 'COMMERCIAL_POLICY_EMPTY_MUTATION: At least one mutable policy field must be provided.');
        $this->assertSame($initialAuditCount, CommercialPlatformPolicyAudit::count());
    }

    public function test_pdf_generation_enabled_rejects_null(): void
    {
        $admin = User::factory()->create(['is_superadmin' => true]);

        $this->actingAs($admin)
            ->patchJson('/api/v1/superadmin/commercial-billing/setup/policy', [
                'reason' => 'Invalid null pdf toggle',
                'pdf_generation_enabled' => null,
            ])
            ->assertStatus(422);
    }

    public function test_reset_to_null_audits_old_and_new_values_properly(): void
    {
        $admin = User::factory()->create(['is_superadmin' => true]);

        // First set values
        $this->actingAs($admin)
            ->patchJson('/api/v1/superadmin/commercial-billing/setup/policy', [
                'reason' => 'Initial setup',
                'payment_terms_days' => 20,
                'default_discount_treatment' => 'after_discount',
            ])
            ->assertOk();

        // Now reset them to null
        $this->actingAs($admin)
            ->patchJson('/api/v1/superadmin/commercial-billing/setup/policy', [
                'reason' => 'Reset terms and discount treatment',
                'payment_terms_days' => null,
                'default_discount_treatment' => null,
            ])
            ->assertOk();

        $audit = CommercialPlatformPolicyAudit::where('reason', 'Reset terms and discount treatment')->first();
        $this->assertNotNull($audit);
        $this->assertSame('Reset terms and discount treatment', $audit->reason);
        $this->assertSame(20, $audit->old_values['payment_terms_days']);
        $this->assertNull($audit->new_values['payment_terms_days']);
        $this->assertSame('after_discount', $audit->old_values['default_discount_treatment']);
        $this->assertNull($audit->new_values['default_discount_treatment']);
    }

    public function test_non_superadmin_cannot_access_or_mutate_policy(): void
    {
        $regularUser = User::factory()->create(['is_superadmin' => false]);

        $this->actingAs($regularUser)
            ->getJson('/api/v1/superadmin/commercial-billing/setup/policy')
            ->assertStatus(403);

        $this->actingAs($regularUser)
            ->patchJson('/api/v1/superadmin/commercial-billing/setup/policy', [
                'reason' => 'Unauthorized update',
                'payment_terms_days' => 12,
            ])
            ->assertStatus(403);

        // Reset auth context
        auth()->forgetGuards();

        $this->getJson('/api/v1/superadmin/commercial-billing/setup/policy')
            ->assertStatus(401);
    }
}
