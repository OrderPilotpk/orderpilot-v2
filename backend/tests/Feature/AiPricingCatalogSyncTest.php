<?php

namespace Tests\Feature;

use App\Domain\AI\Clients\GeminiLlmClient;
use App\Domain\AI\Pricing\AiPricingCatalogSyncService;
use App\Domain\AI\Pricing\AiPricingReadinessService;
use App\Domain\AI\Pricing\AiPricingVersionResolver;
use App\Domain\AI\Pricing\ProviderCallPricingService;
use App\Models\AiModel;
use App\Models\AiModelPricingVersion;
use App\Models\AiProviderCall;
use App\Models\Business;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AiPricingCatalogSyncTest extends TestCase
{
    use RefreshDatabase;

    public function test_catalog_sync_is_idempotent_and_preserves_owner_and_fallback_roles(): void
    {
        $sync = app(AiPricingCatalogSyncService::class);
        $first = $sync->sync();
        $second = $sync->sync();

        $this->assertSame(7, $first['models']['created']);
        $this->assertSame(10, $first['pricing_versions']['created']);
        $this->assertSame(7, $second['models']['unchanged']);
        $this->assertSame(10, $second['pricing_versions']['unchanged']);
        $this->assertSame(7, AiModel::count());
        $this->assertSame(10, AiModelPricingVersion::count());
        $this->assertTrue(AiModel::whereIn('provider_model_id', ['gemini-3.8-flash', 'gemini-3.7-flash', 'gemini-3.1-flash-lite'])->where('enabled_for_businesses', true)->count() === 3);
        $this->assertTrue(AiModel::whereIn('provider_model_id', ['gemini-3.6-flash', 'gemini-3.5-flash', 'gemini-3.5-flash-lite', 'gemini-embedding-001'])->where('enabled_for_businesses', false)->count() === 4);
        $this->assertSame(1, AiModel::where('is_default', true)->count());
        $this->assertSame('gemini-3.1-flash-lite', AiModel::where('is_default', true)->value('provider_model_id'));
    }

    public function test_readiness_covers_fixed_runtime_models_and_marks_moving_alias_intentional(): void
    {
        app(AiPricingCatalogSyncService::class)->sync();
        $rows = app(AiPricingReadinessService::class)->audit(app(GeminiLlmClient::class)->getRuntimeCandidateModels(), Carbon::parse('2026-09-24T12:00:00Z'));

        foreach ($rows as $row) {
            if ($row['dynamic_alias']) {
                $this->assertSame('gemini-flash-lite-latest', $row['model']);

                continue;
            }
            $this->assertTrue($row['catalog'], $row['model']);
            $this->assertTrue($row['active_pricing'], $row['model']);
        }
    }

    public function test_2026_2027_boundary_resolves_new_pricing_for_38_37_and_36(): void
    {
        app(AiPricingCatalogSyncService::class)->sync();
        $business = $this->business();

        foreach (['gemini-3.8-flash', 'gemini-3.7-flash', 'gemini-3.6-flash'] as $modelId) {
            $model = AiModel::where('provider_model_id', $modelId)->firstOrFail();
            $before = $this->createCall($business, $model, Carbon::parse('2026-12-31T23:59:59Z'));
            $atBoundary = $this->createCall($business, $model, Carbon::parse('2027-01-01T00:00:00Z'));

            $beforeResolved = app(AiPricingVersionResolver::class)->resolve($before);
            $boundaryResolved = app(AiPricingVersionResolver::class)->resolve($atBoundary);
            $this->assertSame('standard-2026-09', $beforeResolved['pricing_version']->version);
            $this->assertSame('standard-2027-01', $boundaryResolved['pricing_version']->version);
        }
    }

    public function test_standard_model_pricing_and_modality_specific_rates_are_decimal_strings(): void
    {
        app(AiPricingCatalogSyncService::class)->sync();

        $flash = AiModel::where('provider_model_id', 'gemini-3.5-flash')->firstOrFail()->pricingVersions()->firstOrFail()->pricing_data;
        $lite = AiModel::where('provider_model_id', 'gemini-3.5-flash-lite')->firstOrFail()->pricingVersions()->firstOrFail()->pricing_data;
        $flashLite31 = AiModel::where('provider_model_id', 'gemini-3.1-flash-lite')->firstOrFail()->pricingVersions()->firstOrFail()->pricing_data;

        $this->assertSame('1.50', $flash['input_text_per_million']);
        $this->assertSame('9.00', $flash['output_per_million']);
        $this->assertSame('0.30', $lite['input_audio_per_million']);
        $this->assertSame('0.30', $lite['input_text_per_million']);
        $this->assertSame('0.50', $flashLite31['input_audio_per_million']);
        $this->assertSame('0.25', $flashLite31['input_text_per_million']);
        $this->assertSame('0.025', $flashLite31['cached_input_text_per_million']);
        $this->assertSame('0.05', $flashLite31['cached_input_audio_per_million']);
    }

    public function test_thinking_uses_standard_output_rate_and_cached_audio_is_not_collapsed(): void
    {
        app(AiPricingCatalogSyncService::class)->sync();
        $business = $this->business();
        $flash = AiModel::where('provider_model_id', 'gemini-3.5-flash')->firstOrFail();
        $thinking = $this->createCall($business, $flash, now(), ['output_tokens' => 100, 'thinking_tokens' => 100]);
        app(ProviderCallPricingService::class)->price($thinking);
        $this->assertSame('0.001800000000', $thinking->refresh()->provider_cost_usd);

        $lite31 = AiModel::where('provider_model_id', 'gemini-3.1-flash-lite')->firstOrFail();
        $cachedAudio = $this->createCall($business, $lite31, now(), [
            'input_tokens' => 100,
            'audio_input_tokens' => 60,
            'cached_input_tokens' => 40,
            'raw_usage_metadata' => ['cacheTokensDetails' => [
                ['modality' => 'TEXT', 'tokenCount' => 20],
                ['modality' => 'AUDIO', 'tokenCount' => 20],
            ]],
        ]);
        app(ProviderCallPricingService::class)->price($cachedAudio);
        $breakdown = $cachedAudio->refresh()->cost_breakdown;
        $this->assertSame(40, $breakdown['tokens']['input_audio']);
        $this->assertSame(20, $breakdown['tokens']['cached_input']);
        $this->assertSame(20, $breakdown['tokens']['cached_input_audio']);
    }

    public function test_calculated_historical_call_is_unchanged_by_catalog_sync(): void
    {
        app(AiPricingCatalogSyncService::class)->sync();
        $business = $this->business();
        $model = AiModel::where('provider_model_id', 'gemini-3.8-flash')->firstOrFail();
        $call = $this->createCall($business, $model, Carbon::parse('2026-09-25T00:00:00Z'), ['input_tokens' => 100]);
        app(ProviderCallPricingService::class)->price($call);
        $before = $call->refresh()->only(['pricing_version_id', 'provider_cost_usd', 'cost_status']);

        app(AiPricingCatalogSyncService::class)->sync();
        $this->assertSame($before, $call->refresh()->only(['pricing_version_id', 'provider_cost_usd', 'cost_status']));
    }

    private function business(): Business
    {
        return Business::create(['name' => 'Catalog Test', 'slug' => 'catalog-'.uniqid(), 'type' => 'restaurant', 'phone' => '+923001234567']);
    }

    private function createCall(Business $business, AiModel $model, Carbon $startedAt, array $usage = []): AiProviderCall
    {
        return AiProviderCall::create(array_merge([
            'business_id' => $business->id,
            'provider' => 'gemini',
            'call_type' => 'generate_content',
            'requested_model' => $model->provider_model_id,
            'actual_model' => $model->provider_model_id,
            'status' => 'success',
            'started_at' => $startedAt,
            'completed_at' => $startedAt,
            'cost_status' => 'pending',
        ], $usage));
    }
}
