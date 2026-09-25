<?php

namespace Tests\Feature;

use App\Domain\AI\Clients\GeminiLlmClient;
use App\Domain\AI\Metering\AiProviderCallContext;
use App\Domain\AI\Pricing\ProviderCallPricingService;
use App\Domain\AI\Pricing\AiPricingReadinessService;
use App\Models\AiModel;
use App\Models\AiModelPricingVersion;
use App\Models\AiProviderCall;
use App\Models\Business;
use App\Models\BusinessAiBillingSetting;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class AiProviderCostCalculationTest extends TestCase
{
    use RefreshDatabase;

    public function test_exact_text_output_and_thinking_cost_is_stored_with_auditable_breakdown(): void
    {
        [$business, $model, $version] = $this->catalog(['input_text_per_million' => '0.75', 'output_per_million' => '3.75']);
        $call = $this->createCall($business, $model, ['input_tokens' => 3200, 'output_tokens' => 700, 'thinking_tokens' => 100]);

        app(ProviderCallPricingService::class)->price($call);
        $call->refresh();

        $this->assertSame('calculated', $call->cost_status);
        $this->assertSame('0.005400000000', $call->provider_cost_usd);
        $this->assertSame($version->id, $call->pricing_version_id);
        $this->assertSame(3200, $call->cost_breakdown['tokens']['input_text']);
        $this->assertSame('0.002400000000', $call->cost_breakdown['components_usd']['input_text']);
        $this->assertSame('0.000375000000', $call->cost_breakdown['components_usd']['thinking']);
        $this->assertSame('3.750000000000', $call->cost_breakdown['rates']['thinking_output_per_million']);
    }

    public function test_historical_versions_and_half_open_effective_boundary_are_resolved(): void
    {
        [$business, $model] = $this->catalog(['input_text_per_million' => '1', 'output_per_million' => '2'], 'gemini-history');
        $v1 = AiModelPricingVersion::create(['ai_model_id' => $model->id, 'version' => 'v1', 'effective_from' => '2026-01-01', 'effective_until' => '2026-06-01', 'pricing_data' => ['input_text_per_million' => '1', 'output_per_million' => '2']]);
        $v2 = AiModelPricingVersion::create(['ai_model_id' => $model->id, 'version' => 'v2', 'effective_from' => '2026-06-01', 'pricing_data' => ['input_text_per_million' => '3', 'output_per_million' => '4']]);

        $may = $this->createCall($business, $model, ['input_tokens' => 1], Carbon::parse('2026-05-31 23:59:59'));
        $boundary = $this->createCall($business, $model, ['input_tokens' => 1], Carbon::parse('2026-06-01 00:00:00'));
        app(ProviderCallPricingService::class)->price($may);
        app(ProviderCallPricingService::class)->price($boundary);

        $this->assertSame($v1->id, $may->refresh()->pricing_version_id);
        $this->assertSame($v2->id, $boundary->refresh()->pricing_version_id);
    }

    public function test_actual_model_is_preferred_and_requested_model_is_fallback(): void
    {
        [$business, $requested] = $this->catalog(['input_text_per_million' => '1', 'output_per_million' => '1'], 'gemini-requested');
        $actual = AiModel::create(['provider' => 'gemini', 'provider_model_id' => 'gemini-actual', 'display_name' => 'Actual']);
        $actualVersion = AiModelPricingVersion::create(['ai_model_id' => $actual->id, 'version' => 'actual-v1', 'effective_from' => now()->subDay(), 'pricing_data' => ['input_text_per_million' => '9', 'output_per_million' => '9']]);
        $call = $this->createCall($business, $requested, ['input_tokens' => 1], now(), ['actual_model' => 'models/gemini-actual']);
        app(ProviderCallPricingService::class)->price($call);
        $this->assertSame($actualVersion->id, $call->refresh()->pricing_version_id);

        $fallback = $this->createCall($business, $requested, ['input_tokens' => 1], now(), ['actual_model' => null]);
        app(ProviderCallPricingService::class)->price($fallback);
        $this->assertSame($requested->id, AiModelPricingVersion::find($fallback->refresh()->pricing_version_id)->ai_model_id);
    }

    public function test_explicit_provider_alias_resolves_but_unknown_version_does_not(): void
    {
        [$business, $model] = $this->catalog(['input_text_per_million' => '1', 'output_per_million' => '1'], 'gemini-canonical');
        $model->update(['metadata' => ['provider_aliases' => ['gemini-canonical-001']]]);

        $alias = $this->createCall($business, $model, ['input_tokens' => 10], now(), ['actual_model' => 'gemini-canonical-001']);
        app(ProviderCallPricingService::class)->price($alias);
        $this->assertSame('calculated', $alias->refresh()->cost_status);

        $unknown = $this->createCall($business, $model, ['input_tokens' => 10], now(), ['actual_model' => 'gemini-canonical-002']);
        app(ProviderCallPricingService::class)->price($unknown);
        $this->assertSame('unresolved', $unknown->refresh()->cost_status);
        $this->assertNull($unknown->provider_cost_usd);
    }

    public function test_pricing_readiness_reports_missing_catalog_and_missing_active_price(): void
    {
        [$business, $model] = $this->catalog(['input_text_per_million' => '1', 'output_per_million' => '1'], 'gemini-ready');
        $service = app(AiPricingReadinessService::class);
        $rows = $service->audit(['gemini-ready', 'gemini-no-catalog'], now());

        $this->assertSame(['model' => 'gemini-ready', 'catalog' => true, 'active_pricing' => true, 'dynamic_alias' => false], $rows[0]);
        $this->assertSame(['model' => 'gemini-no-catalog', 'catalog' => false, 'active_pricing' => false, 'dynamic_alias' => false], $rows[1]);

        $model->pricingVersions()->delete();
        $rows = $service->audit(['gemini-ready'], now());
        $this->assertFalse($rows[0]['active_pricing']);
    }

    public function test_unknown_model_and_missing_price_are_unresolved_without_fake_cost(): void
    {
        [$business, $model] = $this->catalog(['input_text_per_million' => '1', 'output_per_million' => '1'], 'gemini-known');
        $unknown = $this->createCall($business, $model, ['input_tokens' => 1], now(), ['requested_model' => 'gemini-unknown', 'actual_model' => null]);
        app(ProviderCallPricingService::class)->price($unknown);
        $this->assertSame('unresolved', $unknown->refresh()->cost_status);
        $this->assertNull($unknown->provider_cost_usd);

        $noPriceModel = AiModel::create(['provider' => 'gemini', 'provider_model_id' => 'gemini-no-price', 'display_name' => 'No Price']);
        $noPrice = $this->createCall($business, $noPriceModel, ['input_tokens' => 1]);
        app(ProviderCallPricingService::class)->price($noPrice);
        $this->assertSame('unresolved', $noPrice->refresh()->cost_status);
        $this->assertNull($noPrice->provider_cost_usd);
    }

    public function test_cached_audio_and_tool_tokens_are_not_double_counted(): void
    {
        [$business, $model] = $this->catalog([
            'input_text_per_million' => '1', 'input_audio_per_million' => '2', 'cached_input_per_million' => '0.5',
            'output_per_million' => '3', 'thinking_output_per_million' => '4',
        ]);
        $call = $this->createCall($business, $model, ['input_tokens' => 1000, 'cached_input_tokens' => 200, 'output_tokens' => 100, 'thinking_tokens' => 50, 'tool_use_prompt_tokens' => 999]);
        app(ProviderCallPricingService::class)->price($call);
        $this->assertSame('0.001400000000', $call->refresh()->provider_cost_usd);
        $this->assertSame(800, $call->cost_breakdown['tokens']['input_text']);
        $this->assertSame(200, $call->cost_breakdown['tokens']['cached_input']);
        $this->assertSame(999, $call->cost_breakdown['tokens']['tool_use_prompt']);

        $audio = $this->createCall($business, $model, ['input_tokens' => 1000, 'audio_input_tokens' => 300]);
        app(ProviderCallPricingService::class)->price($audio);
        $this->assertSame(700, $audio->refresh()->cost_breakdown['tokens']['input_text']);
        $this->assertSame('0.001300000000', $audio->provider_cost_usd);
    }

    public function test_failed_no_usage_is_no_usage_but_failed_usage_can_be_calculated(): void
    {
        [$business, $model] = $this->catalog(['input_text_per_million' => '1', 'output_per_million' => '1']);
        $failed = $this->createCall($business, $model, [], now(), ['status' => 'failed']);
        app(ProviderCallPricingService::class)->price($failed);
        $this->assertSame('no_usage', $failed->refresh()->cost_status);
        $this->assertNull($failed->provider_cost_usd);

        $billableFailure = $this->createCall($business, $model, ['input_tokens' => 10], now(), ['status' => 'failed']);
        app(ProviderCallPricingService::class)->price($billableFailure);
        $this->assertSame('calculated', $billableFailure->refresh()->cost_status);
    }

    public function test_calculated_cost_is_idempotent_after_a_newer_price_is_added(): void
    {
        [$business, $model, $version] = $this->catalog(['input_text_per_million' => '1', 'output_per_million' => '1']);
        $call = $this->createCall($business, $model, ['input_tokens' => 100]);
        $service = app(ProviderCallPricingService::class);
        $service->price($call);
        $original = $call->refresh()->provider_cost_usd;
        AiModelPricingVersion::create(['ai_model_id' => $model->id, 'version' => 'new', 'effective_from' => now()->addMinute(), 'pricing_data' => ['input_text_per_million' => '99', 'output_per_million' => '99']]);
        $service->price($call->refresh());
        $this->assertSame($original, $call->refresh()->provider_cost_usd);
        $this->assertSame($version->id, $call->pricing_version_id);
    }

    public function test_runtime_metering_attempt_is_priced_without_breaking_response(): void
    {
        [$business, $model] = $this->catalog(['input_text_per_million' => '0.75', 'output_per_million' => '3.75']);
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response([
            'responseId' => 'priced-response', 'modelVersion' => $model->provider_model_id,
            'usageMetadata' => ['promptTokenCount' => 10, 'candidatesTokenCount' => 2, 'totalTokenCount' => 12],
            'candidates' => [['content' => ['parts' => [['text' => 'priced reply']]]]],
        ], 200)]);

        $result = (new GeminiLlmClient('secret', $model->provider_model_id))->generateContent([], [], null, new AiProviderCallContext($business->id));
        $call = AiProviderCall::query()->firstOrFail();
        $this->assertSame('priced reply', $result['text']);
        $this->assertSame('calculated', $call->cost_status);
        $this->assertSame('0.000015000000', $call->provider_cost_usd);
    }

    private function catalog(array $pricing, string $modelId = 'gemini-test'): array
    {
        $business = Business::create(['name' => 'Cost Test', 'slug' => 'cost-'.uniqid(), 'type' => 'restaurant', 'phone' => '+923001234567']);
        BusinessAiBillingSetting::create(['business_id' => $business->id, 'billing_type' => 'postpaid']);
        $model = AiModel::create(['provider' => 'gemini', 'provider_model_id' => $modelId, 'display_name' => $modelId]);
        $version = AiModelPricingVersion::create(['ai_model_id' => $model->id, 'version' => 'seed', 'effective_from' => now()->subDay(), 'pricing_data' => $pricing]);

        return [$business, $model, $version];
    }

    private function createCall(Business $business, AiModel $model, array $usage, ?Carbon $startedAt = null, array $overrides = []): AiProviderCall
    {
        return AiProviderCall::create(array_merge([
            'business_id' => $business->id, 'provider' => 'gemini', 'call_type' => 'generate_content',
            'requested_model' => $model->provider_model_id, 'actual_model' => $model->provider_model_id,
            'status' => 'success', 'started_at' => $startedAt ?: now(), 'completed_at' => now(),
            'cost_status' => 'pending',
        ], $usage, $overrides));
    }
}
