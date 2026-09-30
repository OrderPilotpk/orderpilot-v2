<?php

namespace Tests\Feature;

use App\Domain\AI\Statements\BusinessAiBillingStatementService;
use App\Models\AiModel;
use App\Models\AiProviderCall;
use App\Models\Business;
use App\Models\BusinessAiBillingSetting;
use App\Models\BusinessMember;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class AiBillingApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_owner_reads_are_tenant_scoped_and_credential_secret_is_never_returned(): void
    {
        [$owner, $business] = $this->businessWithOwner();
        $other = $this->business();

        $response = $this->actingAs($owner)->withHeader('X-Business-Id', $business->id)
            ->getJson('/api/v1/ai/usage');

        $response->assertOk()->assertJsonPath('data.business.id', $business->id);
        $this->actingAs($owner)->withHeader('X-Business-Id', $other->id)
            ->getJson('/api/v1/ai/usage')->assertForbidden();

        $this->actingAs($owner)->withHeader('X-Business-Id', $business->id)
            ->patchJson('/api/v1/ai/provider', ['provider_mode' => 'managed'])
            ->assertStatus(410)->assertJsonPath('error.code', 'FEATURE_DISABLED');
        $this->actingAs($owner)->withHeader('X-Business-Id', $business->id)
            ->patchJson('/api/v1/ai/provider', ['provider_mode' => 'business_api'])
            ->assertStatus(410);
        $this->actingAs($owner)->withHeader('X-Business-Id', $business->id)
            ->putJson('/api/v1/ai/credential', ['api_key' => 'gemini-secret-key-123'])
            ->assertStatus(410);
        $this->actingAs($owner)->withHeader('X-Business-Id', $business->id)
            ->deleteJson('/api/v1/ai/credential')
            ->assertStatus(410);

        $this->assertDatabaseMissing('business_ai_credentials', ['business_id' => $business->id]);
    }

    public function test_manager_can_read_but_cannot_mutate_owner_ai_configuration(): void
    {
        [$owner, $business] = $this->businessWithOwner();
        $manager = User::factory()->create();
        BusinessMember::create(['business_id' => $business->id, 'user_id' => $manager->id, 'role' => 'manager', 'is_active' => true]);

        $this->actingAs($manager)->withHeader('X-Business-Id', $business->id)
            ->getJson('/api/v1/ai/provider')->assertOk();
        $this->actingAs($manager)->withHeader('X-Business-Id', $business->id)
            ->patchJson('/api/v1/ai/provider', ['provider_mode' => 'managed'])
            ->assertForbidden();
        $this->assertNotNull($owner);
    }

    public function test_owner_model_selection_is_limited_to_approved_gemini_models(): void
    {
        [$owner, $business] = $this->businessWithOwner();
        $approved = AiModel::create(['provider' => 'gemini', 'provider_model_id' => 'gemini-2.5-flash', 'display_name' => 'Gemini Flash', 'status' => 'active', 'enabled_for_businesses' => true]);
        $disabled = AiModel::create(['provider' => 'gemini', 'provider_model_id' => 'gemini-disabled', 'display_name' => 'Disabled', 'status' => 'disabled', 'enabled_for_businesses' => false]);

        $this->actingAs($owner)->withHeader('X-Business-Id', $business->id)
            ->getJson('/api/v1/ai/models')->assertOk()->assertJsonFragment(['id' => $approved->id])
            ->assertJsonMissing(['id' => $disabled->id]);
        $this->actingAs($owner)->withHeader('X-Business-Id', $business->id)
            ->patchJson('/api/v1/ai/provider', ['provider_mode' => 'managed', 'selected_model_id' => $disabled->id])
            ->assertStatus(410)->assertJsonPath('error.code', 'FEATURE_DISABLED');
    }

    public function test_super_admin_can_manage_byok_without_secret_disclosure_and_can_read_internal_surfaces(): void
    {
        $admin = User::factory()->create(['is_superadmin' => true]);
        $business = $this->business();
        $model = AiModel::create([
            'provider' => 'gemini',
            'provider_model_id' => 'gemini-admin',
            'display_name' => 'Admin Model',
            'status' => 'active',
            'approval_status' => 'approved',
            'runtime_compatible' => true,
            'business_selectable' => true,
            'enabled_for_businesses' => true,
        ]);

        $this->actingAs($admin)->patchJson("/api/v1/superadmin/businesses/{$business->id}/ai/provider", [
            'provider_mode' => 'business_api', 'selected_model_id' => $model->id, 'reason' => 'Enable customer-owned credential',
        ])->assertOk()->assertJsonPath('data.provider_mode', 'business_api')->assertJsonPath('data.model_inheritance', 'override');
        $credentialResponse = $this->actingAs($admin)->putJson("/api/v1/superadmin/businesses/{$business->id}/ai/credential", ['api_key' => 'admin-secret-key-123'])
            ->assertCreated()->assertJsonPath('data.last_four', '-123');
        $this->assertStringNotContainsString('admin-secret-key-123', $credentialResponse->getContent());
        $credential = $business->aiCredential()->firstOrFail();
        $this->assertNotSame('admin-secret-key-123', $credential->getRawOriginal('encrypted_secret'));
        $this->assertDatabaseHas('ai_configuration_audits', ['business_id' => $business->id, 'action' => 'byok_credential_added']);
        $this->actingAs($admin)->deleteJson("/api/v1/superadmin/businesses/{$business->id}/ai/credential")
            ->assertOk()->assertJsonPath('data.configured', false);
        $this->assertDatabaseMissing('business_ai_credentials', ['business_id' => $business->id]);

        // Obsolete prepaid customer billing writes are deliberately retired; AI is now internal cost observability.
        $this->actingAs($admin)->postJson("/api/v1/superadmin/businesses/{$business->id}/ai/budget-entries", [
            'amount' => '100.50', 'entry_type' => 'top_up', 'reference' => 'ADMIN-1',
        ])->assertStatus(410)->assertJsonPath('error.code', 'FEATURE_RETIRED');

        $this->actingAs($admin)->getJson('/api/v1/superadmin/ai/overview')->assertOk()->assertJsonStructure(['data' => ['period', 'calls', 'tokens', 'internal_provider_cost', 'unresolved_cost_calls', 'latency_ms']]);
        $this->actingAs($admin)->getJson('/api/v1/superadmin/ai/businesses')->assertOk()->assertJsonFragment(['id' => $business->id]);
        $this->actingAs($admin)->getJson('/api/v1/superadmin/ai/models')->assertOk()->assertJsonFragment(['id' => $model->id]);
    }

    public function test_super_admin_can_verify_byok_and_invalid_credentials_fail_closed(): void
    {
        $admin = User::factory()->create(['is_superadmin' => true]);
        $business = $this->business();
        $url = "/api/v1/superadmin/businesses/{$business->id}/ai/credential";
        $this->actingAs($admin)->putJson($url, ['api_key' => 'verification-secret-1234'])->assertCreated();

        Http::fakeSequence()->push(['models' => []], 200)->push(['error' => ['message' => 'rejected']], 401);
        $verified = $this->actingAs($admin)->postJson($url.'/test')->assertOk()
            ->assertJsonPath('data.status', 'valid')->assertJsonMissing(['api_key' => 'verification-secret-1234']);
        $this->assertStringNotContainsString('verification-secret-1234', $verified->getContent());
        $this->assertNotNull($business->aiCredential()->firstOrFail()->verified_at);

        $this->actingAs($admin)->postJson($url.'/test')->assertStatus(422)->assertJsonPath('error.code', 'CREDENTIAL_VERIFICATION_FAILED');
        $this->assertSame('invalid', $business->aiCredential()->firstOrFail()->status);
    }

    public function test_internal_only_provider_cost_is_included_in_internal_cost_overview(): void
    {
        $admin = User::factory()->create(['is_superadmin' => true]);
        $business = $this->business();
        $call = AiProviderCall::create([
            'business_id' => $business->id, 'provider' => 'gemini', 'provider_mode' => 'managed',
            'call_type' => 'generate_content', 'requested_model' => 'gemini-test', 'actual_model' => 'gemini-test',
            'status' => 'success', 'metering_state' => 'finalized', 'cost_status' => 'calculated',
            'financial_status' => 'internal_only', 'provider_cost_usd' => '1.250000000000',
            'provider_cost_pkr' => '350.000000000000', 'input_tokens' => 10, 'output_tokens' => 20,
            'total_tokens' => 30, 'started_at' => now(), 'completed_at' => now(),
        ]);
        // The overview uses half-open created_at bounds; make this fixture
        // unambiguously inside the default 30-day window.
        $call->forceFill(['created_at' => now()->subMinute(), 'updated_at' => now()->subMinute()])->save();

        $this->actingAs($admin)->getJson('/api/v1/superadmin/ai/overview')
            ->assertOk()->assertJsonPath('data.internal_provider_cost.usd.display_minor', 125)
            ->assertJsonPath('data.internal_provider_cost.pkr.display_minor', 35000)
            ->assertJsonPath('data.tokens.input', 10)->assertJsonPath('data.tokens.output', 20);
    }

    public function test_super_admin_cannot_use_historical_managed_fee_as_commercial_pricing(): void
    {
        $admin = User::factory()->create(['is_superadmin' => true]);
        $business = $this->business();
        BusinessAiBillingSetting::create(['business_id' => $business->id, 'billing_type' => 'postpaid', 'currency' => 'PKR', 'postpaid_spend_limit_minor' => 100000, 'billing_cycle_anchor' => 1]);

        $this->actingAs($admin)->patchJson('/api/v1/superadmin/ai/settings/managed-fee', ['percent' => '17.500'])
            ->assertStatus(410)->assertJsonPath('error.code', 'FEATURE_DISABLED');
        $this->actingAs($admin)->getJson('/api/v1/superadmin/ai/settings/managed-fee')
            ->assertOk()->assertJsonStructure(['data' => ['percent']]);
    }

    public function test_super_admin_global_default_is_atomic_runtime_source_of_truth(): void
    {
        $admin = User::factory()->create(['is_superadmin' => true]);
        $old = AiModel::create(['provider' => 'gemini', 'provider_model_id' => 'gemini-old', 'display_name' => 'Old', 'status' => 'active', 'approval_status' => 'approved', 'runtime_compatible' => true, 'business_selectable' => true, 'enabled_for_businesses' => true, 'is_default' => true]);
        $new = AiModel::create(['provider' => 'gemini', 'provider_model_id' => 'gemini-new', 'display_name' => 'New', 'status' => 'active', 'approval_status' => 'approved', 'runtime_compatible' => true, 'business_selectable' => true, 'enabled_for_businesses' => true, 'is_default' => false, 'capabilities' => ['text', 'function_calling']]);

        $this->actingAs($admin)->patchJson("/api/v1/superadmin/ai/models/{$new->id}/default", ['reason' => 'Runtime upgrade'])
            ->assertOk()->assertJsonPath('data.is_default', true);
        $this->assertFalse((bool) $old->fresh()->is_default);
        $this->assertTrue((bool) $new->fresh()->is_default);
        $this->assertDatabaseHas('ai_configuration_audits', ['action' => 'global_model_changed', 'reason' => 'Runtime upgrade']);

        $disabled = AiModel::create(['provider' => 'gemini', 'provider_model_id' => 'gemini-disabled-2', 'display_name' => 'Disabled', 'status' => 'disabled', 'enabled_for_businesses' => false]);
        $this->actingAs($admin)->patchJson("/api/v1/superadmin/ai/models/{$disabled->id}/default", ['reason' => 'Invalid'])
            ->assertStatus(422);
        $this->assertTrue((bool) $new->fresh()->is_default);
    }

    public function test_non_super_admin_cannot_use_admin_ai_controls(): void
    {
        $user = User::factory()->create(['is_superadmin' => false]);
        $this->actingAs($user)->getJson('/api/v1/superadmin/ai/overview')->assertForbidden();
    }

    private function businessWithOwner(): array
    {
        $business = $this->business();
        $owner = User::factory()->create();
        BusinessMember::create(['business_id' => $business->id, 'user_id' => $owner->id, 'role' => 'owner', 'is_active' => true]);

        return [$owner, $business];
    }

    private function business(): Business
    {
        return Business::create([
            'name' => 'API Test Business '.uniqid(), 'slug' => 'api-test-'.uniqid(),
            'type' => 'restaurant', 'phone' => '+923001234567', 'plan' => 'Business',
            'ai_enabled' => true, 'is_active' => true, 'approval_status' => 'approved',
        ]);
    }
}
