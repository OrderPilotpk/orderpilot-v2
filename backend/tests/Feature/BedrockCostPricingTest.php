<?php

namespace Tests\Feature;

use App\Domain\AI\Pricing\BedrockProviderCostCalculator;
use App\Domain\AI\Pricing\PricingResolutionException;
use App\Domain\AI\Pricing\ProviderCallPricingService;
use App\Models\AiProviderCall;
use App\Models\Business;
use App\Models\FxRateSnapshot;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Tests\TestCase;

/**
 * Bedrock calls were never priced ("Bedrock pricing is not enabled in Phase 2"), so no rupee cost existed for the
 * bot's own AI usage. With ai.bedrock.pricing_enabled the call cost is computed from the recorded tokens.
 */
class BedrockCostPricingTest extends TestCase
{
    use RefreshDatabase;

    private Business $business;

    protected function setUp(): void
    {
        parent::setUp();
        $this->business = Business::create(['name' => 'Pricing Test', 'slug' => 'pricing-'.uniqid(), 'type' => 'restaurant', 'phone' => '+923001234567']);
    }

    private function makeCall(string $model, array $usage = [], array $extra = []): AiProviderCall
    {
        return AiProviderCall::create(array_merge([
            'business_id' => $this->business->id,
            'provider' => 'bedrock',
            'provider_mode' => 'managed',
            'call_type' => 'converse',
            'requested_model' => $model,
            'actual_model' => $model,
            'status' => 'success',
            'metering_state' => AiProviderCall::METERING_STATE_FINALIZED,
            'cost_status' => 'unresolved',
            'financial_status' => 'pending',
            'input_tokens' => 13690,
            'output_tokens' => 149,
            'cached_input_tokens' => 0,
            'started_at' => now(),
        ], $usage, $extra));
    }

    public function test_haiku_call_cost_matches_the_price_list(): void
    {
        $result = app(BedrockProviderCostCalculator::class)->calculate($this->makeCall('global.anthropic.claude-haiku-5-5'));

        // 13,690 x $0.10/M + 149 x $0.50/M
        $this->assertSame('0.001443500000', $result->totalUsd);
        $this->assertSame('USD', $result->currency);
    }

    public function test_sonnet_call_cost_matches_the_price_list(): void
    {
        $result = app(BedrockProviderCostCalculator::class)->calculate($this->makeCall('global.anthropic.claude-sonnet-5-5'));

        // 13,690 x $2/M + 149 x $10/M
        $this->assertSame('0.028870000000', $result->totalUsd);
    }

    public function test_cache_read_and_cache_write_tokens_are_priced_separately(): void
    {
        $call = $this->makeCall('global.anthropic.claude-haiku-5-5', [
            'input_tokens' => 1000, 'output_tokens' => 100, 'cached_input_tokens' => 10000,
            'raw_usage_metadata' => ['cacheWriteInputTokens' => 4000],
        ]);

        $result = app(BedrockProviderCostCalculator::class)->calculate($call);

        // input 1000 x 0.10 + output 100 x 0.50 + read 10000 x 0.01 + write 4000 x 0.125, per million
        $this->assertSame('0.000100000000', $result->componentsUsd['input']);
        $this->assertSame('0.000050000000', $result->componentsUsd['output']);
        $this->assertSame('0.000100000000', $result->componentsUsd['cache_read']);
        $this->assertSame('0.000500000000', $result->componentsUsd['cache_write']);
        $this->assertSame('0.000750000000', $result->totalUsd);
    }

    public function test_a_very_long_haiku_prompt_uses_the_long_context_rates(): void
    {
        $call = $this->makeCall('global.anthropic.claude-haiku-5-5', ['input_tokens' => 200000, 'output_tokens' => 1000]);

        $result = app(BedrockProviderCostCalculator::class)->calculate($call);

        // 200,000 x $0.50/M + 1,000 x $2.50/M
        $this->assertSame('0.102500000000', $result->totalUsd);
    }

    public function test_a_model_without_a_rate_is_refused_and_never_guessed(): void
    {
        $this->expectException(PricingResolutionException::class);
        $this->expectExceptionMessage('No Bedrock rate is configured');

        app(BedrockProviderCostCalculator::class)->calculate($this->makeCall('some.unknown-model-v1:0'));
    }

    public function test_pricing_is_off_by_default_and_the_call_stays_unresolved(): void
    {
        $this->assertFalse((bool) Config::get('ai.bedrock.pricing_enabled'));

        $call = app(ProviderCallPricingService::class)->price($this->makeCall('global.anthropic.claude-haiku-5-5'));

        $this->assertSame('unresolved', $call->cost_status);
        $this->assertNull($call->provider_cost_usd);
    }

    public function test_when_enabled_the_call_is_priced_and_the_breakdown_is_stored(): void
    {
        Config::set('ai.bedrock.pricing_enabled', true);

        $call = app(ProviderCallPricingService::class)->price($this->makeCall('global.anthropic.claude-haiku-5-5'));

        $this->assertSame('calculated', $call->cost_status);
        $this->assertEquals(0.0014435, (float) $call->provider_cost_usd);
        $this->assertSame('aws-bedrock-price-list-2026-10-30', $call->cost_breakdown['pricing_version']);
        $this->assertNull($call->pricing_error);
    }

    public function test_when_enabled_an_unknown_model_stays_unresolved_with_a_clear_reason(): void
    {
        Config::set('ai.bedrock.pricing_enabled', true);

        $call = app(ProviderCallPricingService::class)->price($this->makeCall('some.unknown-model-v1:0'));

        $this->assertSame('unresolved', $call->cost_status);
        $this->assertStringContainsString('No Bedrock rate is configured', (string) $call->pricing_error);
    }

    public function test_a_call_with_no_usage_is_not_priced(): void
    {
        Config::set('ai.bedrock.pricing_enabled', true);

        $call = app(ProviderCallPricingService::class)->price($this->makeCall('global.anthropic.claude-haiku-5-5', ['input_tokens' => 0, 'output_tokens' => 0]));

        $this->assertSame('no_usage', $call->cost_status);
    }

    public function test_the_backfill_command_prices_old_calls_and_converts_them_to_rupees(): void
    {
        FxRateSnapshot::create(['base_currency' => 'USD', 'quote_currency' => 'PKR', 'rate' => '280.000000000000', 'effective_from' => now()->subDay()]);
        $old = $this->makeCall('global.anthropic.claude-haiku-5-5');
        $unknown = $this->makeCall('some.unknown-model-v1:0');

        $this->artisan('ai:price-bedrock-calls')->expectsOutputToContain('Bedrock pricing is off')->assertFailed();

        Config::set('ai.bedrock.pricing_enabled', true);
        $this->artisan('ai:price-bedrock-calls', ['--dry-run' => true])->expectsOutputToContain('would be priced')->assertSuccessful();
        $this->assertSame('unresolved', $old->fresh()->cost_status, 'A dry run changes nothing.');

        $this->artisan('ai:price-bedrock-calls')->expectsOutputToContain('Priced 1 call(s); 1 stay unresolved')->assertSuccessful();

        $this->assertSame('calculated', $old->fresh()->cost_status);
        $this->assertEquals(0.0014435 * 280, (float) $old->fresh()->provider_cost_pkr, '', 0.0001);
        $this->assertSame('unresolved', $unknown->fresh()->cost_status);
    }
}
