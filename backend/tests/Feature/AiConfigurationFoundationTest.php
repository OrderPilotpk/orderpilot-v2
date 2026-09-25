<?php

namespace Tests\Feature;

use App\Models\AiModel;
use App\Models\AiModelPricingVersion;
use App\Models\Business;
use App\Models\BusinessAiBillingSetting;
use App\Models\BusinessAiBudgetEntry;
use App\Models\BusinessAiCredential;
use App\Models\BusinessAiSetting;
use App\Models\User;
use App\Services\PlatformSettingsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class AiConfigurationFoundationTest extends TestCase
{
    use RefreshDatabase;

    public function test_business_ai_setting_supports_provider_modes_and_selected_model(): void
    {
        $business = $this->business('managed-store');
        $owner = User::factory()->create();
        $model = AiModel::query()->create([
            'provider' => AiModel::PROVIDER_GEMINI,
            'provider_model_id' => 'preview-gemini-3-8-flash',
            'display_name' => 'Preview Gemini 3.8 Flash',
            'tier' => 'premium',
            'status' => AiModel::STATUS_ACTIVE,
            'enabled_for_businesses' => true,
            'is_default' => true,
        ]);

        $setting = BusinessAiSetting::query()->create([
            'business_id' => $business->id,
            'provider' => BusinessAiSetting::PROVIDER_GEMINI,
            'provider_mode' => BusinessAiSetting::PROVIDER_MODE_MANAGED,
            'selected_model_id' => $model->id,
            'configured_by_type' => BusinessAiSetting::CONFIGURED_BY_OWNER,
            'configured_by_id' => $owner->id,
            'connection_status' => BusinessAiSetting::CONNECTION_CONNECTED,
            'last_verified_at' => now(),
        ]);

        $this->assertSame(BusinessAiSetting::PROVIDER_MODE_MANAGED, $setting->provider_mode);
        $this->assertTrue($setting->selectedModel->is($model));
        $this->assertTrue($business->fresh()->aiSetting->is($setting));
        $this->assertDatabaseMissing('business_ai_credentials', ['business_id' => $business->id]);

        $businessApiBusiness = $this->business('business-api-store');
        $businessApiSetting = BusinessAiSetting::query()->create([
            'business_id' => $businessApiBusiness->id,
            'provider_mode' => BusinessAiSetting::PROVIDER_MODE_BUSINESS_API,
            'connection_status' => BusinessAiSetting::CONNECTION_UNVERIFIED,
        ]);

        $this->assertSame(BusinessAiSetting::PROVIDER_MODE_BUSINESS_API, $businessApiSetting->provider_mode);
    }

    public function test_business_api_credential_is_encrypted_and_hidden_from_serialization(): void
    {
        $business = $this->business('credential-store');
        $fakeSecret = 'task4-fake-credential-not-a-real-key';

        $credential = BusinessAiCredential::query()->create([
            'business_id' => $business->id,
            'provider' => BusinessAiCredential::PROVIDER_GEMINI,
            'credential_type' => BusinessAiCredential::TYPE_API_KEY,
            'encrypted_secret' => $fakeSecret,
            'key_last_four' => 'TEST',
            'status' => BusinessAiCredential::STATUS_UNVERIFIED,
            'configured_by_type' => BusinessAiSetting::CONFIGURED_BY_SUPER_ADMIN,
        ]);

        $rawStoredValue = DB::table('business_ai_credentials')->where('id', $credential->id)->value('encrypted_secret');

        $this->assertNotSame($fakeSecret, $rawStoredValue);
        $this->assertSame($fakeSecret, $credential->fresh()->encrypted_secret);
        $this->assertArrayNotHasKey('encrypted_secret', $credential->fresh()->toArray());
        $this->assertTrue($business->fresh()->aiCredential->is($credential));
    }

    public function test_billing_settings_store_prepaid_postpaid_and_precise_custom_fee_without_totals(): void
    {
        $prepaidBusiness = $this->business('prepaid-store');
        $prepaid = BusinessAiBillingSetting::query()->create([
            'business_id' => $prepaidBusiness->id,
            'billing_type' => BusinessAiBillingSetting::BILLING_TYPE_PREPAID,
            'currency' => 'PKR',
            'hard_stop_enabled' => true,
            'alert_thresholds' => [50, 80, 90, 95, 100],
            'managed_fee_mode' => BusinessAiBillingSetting::FEE_MODE_GLOBAL,
        ]);

        $postpaidBusiness = $this->business('postpaid-store');
        $postpaid = BusinessAiBillingSetting::query()->create([
            'business_id' => $postpaidBusiness->id,
            'billing_type' => BusinessAiBillingSetting::BILLING_TYPE_POSTPAID,
            'currency' => 'PKR',
            'postpaid_spend_limit_minor' => 4_000_000,
            'hard_stop_enabled' => false,
            'alert_thresholds' => [80, 100],
            'managed_fee_mode' => BusinessAiBillingSetting::FEE_MODE_CUSTOM,
            'managed_fee_percent' => '8.500',
            'billing_cycle_anchor' => 1,
        ]);

        $this->assertSame(BusinessAiBillingSetting::BILLING_TYPE_PREPAID, $prepaid->billing_type);
        $this->assertSame([50, 80, 90, 95, 100], $prepaid->alert_thresholds);
        $this->assertSame(4_000_000, $postpaid->postpaid_spend_limit_minor);
        $this->assertSame('8.500', $postpaid->managed_fee_percent);
        $this->assertFalse($postpaid->hard_stop_enabled);
        $this->assertTrue($postpaidBusiness->fresh()->aiBillingSetting->is($postpaid));
    }

    public function test_manual_prepaid_top_up_uses_integer_minor_units(): void
    {
        $business = $this->business('budget-store');
        $admin = User::factory()->create(['is_superadmin' => true]);

        $entry = BusinessAiBudgetEntry::query()->create([
            'business_id' => $business->id,
            'entry_type' => BusinessAiBudgetEntry::ENTRY_TYPE_TOP_UP,
            'amount_minor' => 2_000_000,
            'currency' => 'PKR',
            'notes' => 'Task 4 fake manual top-up',
            'created_by_type' => BusinessAiSetting::CONFIGURED_BY_SUPER_ADMIN,
            'created_by_id' => $admin->id,
            'reference' => 'PREVIEW-TOPUP-001',
        ]);

        $this->assertSame(2_000_000, $entry->amount_minor);
        $this->assertDatabaseHas('business_ai_budget_entries', [
            'id' => $entry->id,
            'amount_minor' => 2_000_000,
            'currency' => 'PKR',
        ]);
        $this->assertTrue($business->fresh()->aiBudgetEntries->contains($entry));
    }

    public function test_pricing_versions_preserve_decimal_strings_and_can_coexist_historically(): void
    {
        $model = AiModel::query()->create([
            'provider' => AiModel::PROVIDER_GEMINI,
            'provider_model_id' => 'preview-gemini-pricing-model',
            'display_name' => 'Preview Pricing Model',
        ]);

        $first = AiModelPricingVersion::query()->create([
            'ai_model_id' => $model->id,
            'version' => 'preview-v1',
            'currency' => 'USD',
            'effective_from' => now()->subMonth(),
            'effective_until' => now()->subDay(),
            'status' => AiModelPricingVersion::STATUS_EXPIRED,
            'pricing_data' => ['input_text_per_million' => '0.750', 'output_per_million' => '3.750'],
        ]);
        $second = AiModelPricingVersion::query()->create([
            'ai_model_id' => $model->id,
            'version' => 'preview-v2',
            'currency' => 'USD',
            'effective_from' => now(),
            'status' => AiModelPricingVersion::STATUS_ACTIVE,
            'pricing_data' => ['input_text_per_million' => '0.800', 'output_per_million' => '4.000'],
        ]);

        $this->assertSame('0.750', $first->pricing_data['input_text_per_million']);
        $this->assertCount(2, $model->fresh()->pricingVersions);
        $this->assertTrue($second->aiModel->is($model));
    }

    public function test_global_managed_ai_fee_is_read_from_existing_system_settings_architecture(): void
    {
        DB::table('system_settings')->updateOrInsert(
            ['key' => PlatformSettingsService::MANAGED_AI_SERVICE_FEE_KEY],
            ['value' => json_encode(['percent' => '12.250']), 'updated_at' => now(), 'created_at' => now()]
        );

        $this->assertSame('12.250', app(PlatformSettingsService::class)->getManagedAiServiceFeePercent());
    }

    private function business(string $slug): Business
    {
        return Business::query()->create([
            'name' => ucfirst(str_replace('-', ' ', $slug)),
            'slug' => $slug,
            'type' => 'restaurant',
            'is_active' => true,
            'ai_enabled' => true,
        ]);
    }
}
