<?php

namespace Tests\Feature;

use App\Models\AiModel;
use App\Models\Business;
use App\Models\BusinessAiSetting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BusinessModelOverrideValidationTest extends TestCase
{
    use RefreshDatabase;

    public function test_unapproved_discovered_model_is_rejected_for_business_override(): void
    {
        $admin = User::factory()->create(['is_superadmin' => true]);
        $business = $this->business();

        $unapprovedModel = AiModel::create([
            'provider' => 'gemini',
            'provider_model_id' => 'gemini-discovered-raw',
            'display_name' => 'Gemini Discovered Raw',
            'tier' => 'flash',
            'status' => 'active',
            'approval_status' => 'discovered',
            'runtime_compatible' => true,
            'business_selectable' => true,
            'enabled_for_businesses' => true,
            'is_internal' => false,
            'fallback_only' => false,
        ]);

        $this->actingAs($admin)->patchJson("/api/v1/superadmin/businesses/{$business->id}/ai/provider", [
            'provider_mode' => 'managed',
            'selected_model_id' => $unapprovedModel->id,
            'reason' => 'Testing unapproved model',
        ])->assertStatus(422);
    }

    public function test_internal_embedding_model_is_rejected_for_business_override(): void
    {
        $admin = User::factory()->create(['is_superadmin' => true]);
        $business = $this->business();

        $internalModel = AiModel::create([
            'provider' => 'gemini',
            'provider_model_id' => 'gemini-embedding-001',
            'display_name' => 'Gemini Embedding 001',
            'tier' => 'standard',
            'status' => 'active',
            'approval_status' => 'approved',
            'runtime_compatible' => true,
            'business_selectable' => true,
            'enabled_for_businesses' => true,
            'is_internal' => true,
            'fallback_only' => false,
        ]);

        $this->actingAs($admin)->patchJson("/api/v1/superadmin/businesses/{$business->id}/ai/provider", [
            'provider_mode' => 'managed',
            'selected_model_id' => $internalModel->id,
            'reason' => 'Testing internal model',
        ])->assertStatus(422);
    }

    public function test_fallback_only_model_is_rejected_for_business_override(): void
    {
        $admin = User::factory()->create(['is_superadmin' => true]);
        $business = $this->business();

        $fallbackModel = AiModel::create([
            'provider' => 'gemini',
            'provider_model_id' => 'gemini-3.5-flash-fallback',
            'display_name' => 'Gemini 3.5 Flash Fallback',
            'tier' => 'standard',
            'status' => 'active',
            'approval_status' => 'approved',
            'runtime_compatible' => true,
            'business_selectable' => true,
            'enabled_for_businesses' => true,
            'is_internal' => false,
            'fallback_only' => true,
        ]);

        $this->actingAs($admin)->patchJson("/api/v1/superadmin/businesses/{$business->id}/ai/provider", [
            'provider_mode' => 'managed',
            'selected_model_id' => $fallbackModel->id,
            'reason' => 'Testing fallback model',
        ])->assertStatus(422);
    }

    public function test_incompatible_model_is_rejected_for_business_override(): void
    {
        $admin = User::factory()->create(['is_superadmin' => true]);
        $business = $this->business();

        $incompatibleModel = AiModel::create([
            'provider' => 'gemini',
            'provider_model_id' => 'gemini-legacy-incompatible',
            'display_name' => 'Gemini Legacy Incompatible',
            'tier' => 'standard',
            'status' => 'active',
            'approval_status' => 'approved',
            'runtime_compatible' => false,
            'business_selectable' => true,
            'enabled_for_businesses' => true,
            'is_internal' => false,
            'fallback_only' => false,
        ]);

        $this->actingAs($admin)->patchJson("/api/v1/superadmin/businesses/{$business->id}/ai/provider", [
            'provider_mode' => 'managed',
            'selected_model_id' => $incompatibleModel->id,
            'reason' => 'Testing incompatible model',
        ])->assertStatus(422);
    }

    public function test_approved_compatible_model_is_accepted_for_business_override(): void
    {
        $admin = User::factory()->create(['is_superadmin' => true]);
        $business = $this->business();

        $approvedModel = AiModel::create([
            'provider' => 'gemini',
            'provider_model_id' => 'gemini-3.7-flash',
            'display_name' => 'Gemini 3.7 Flash',
            'tier' => 'standard',
            'status' => 'active',
            'approval_status' => 'approved',
            'runtime_compatible' => true,
            'business_selectable' => true,
            'enabled_for_businesses' => true,
            'is_internal' => false,
            'fallback_only' => false,
        ]);

        $response = $this->actingAs($admin)->patchJson("/api/v1/superadmin/businesses/{$business->id}/ai/provider", [
            'provider_mode' => 'managed',
            'selected_model_id' => $approvedModel->id,
            'reason' => 'Setting approved model override',
        ])->assertOk();

        $response->assertJsonPath('data.selected_model.id', $approvedModel->id)
            ->assertJsonPath('data.model_inheritance', 'override');

        $this->assertSame($approvedModel->id, $business->fresh()->aiSetting->selected_model_id);
    }

    public function test_null_override_inherits_global_default(): void
    {
        $admin = User::factory()->create(['is_superadmin' => true]);
        $business = $this->business();

        $globalDefault = AiModel::create([
            'provider' => 'gemini',
            'provider_model_id' => 'gemini-3.1-flash-lite',
            'display_name' => 'Gemini 3.1 Flash-Lite',
            'tier' => 'economy',
            'status' => 'active',
            'approval_status' => 'approved',
            'runtime_compatible' => true,
            'business_selectable' => true,
            'enabled_for_businesses' => true,
            'is_internal' => false,
            'fallback_only' => false,
            'is_default' => true,
        ]);

        $override = AiModel::create([
            'provider' => 'gemini',
            'provider_model_id' => 'gemini-3.7-flash',
            'display_name' => 'Gemini 3.7 Flash',
            'tier' => 'standard',
            'status' => 'active',
            'approval_status' => 'approved',
            'runtime_compatible' => true,
            'business_selectable' => true,
            'enabled_for_businesses' => true,
            'is_internal' => false,
            'fallback_only' => false,
        ]);

        BusinessAiSetting::create([
            'business_id' => $business->id,
            'provider' => 'gemini',
            'provider_mode' => 'managed',
            'selected_model_id' => $override->id,
        ]);

        // Clear override by setting selected_model_id to null
        $response = $this->actingAs($admin)->patchJson("/api/v1/superadmin/businesses/{$business->id}/ai/provider", [
            'provider_mode' => 'managed',
            'selected_model_id' => null,
            'reason' => 'Reset to global default',
        ])->assertOk();

        $response->assertJsonPath('data.selected_model', null)
            ->assertJsonPath('data.model_inheritance', 'global');

        $this->assertNull($business->fresh()->aiSetting->selected_model_id);
    }

    private function business(): Business
    {
        return Business::create([
            'name' => 'Model Validation '.uniqid(),
            'slug' => 'model-val-'.uniqid(),
            'type' => 'restaurant',
            'phone' => '+923001234567',
            'currency' => 'PKR',
            'is_active' => true,
            'approval_status' => 'approved',
        ]);
    }
}
