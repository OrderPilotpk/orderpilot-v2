<?php

namespace Tests\Feature;

use App\Domain\AI\Clients\GeminiLlmClient;
use App\Domain\AI\Financial\AiProviderCallFinancializer;
use App\Domain\AI\Financial\FxRateSnapshotResolver;
use App\Domain\AI\Metering\AiProviderCallContext;
use App\Domain\AI\Pricing\AiPricingCatalogSyncService;
use App\Domain\AI\Pricing\DecimalMath;
use App\Models\AiProviderCall;
use App\Models\Business;
use App\Models\BusinessAiBillingSetting;
use App\Models\BusinessAiSetting;
use App\Models\FxRateSnapshot;
use App\Services\PlatformSettingsService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class AiFinancializationTest extends TestCase
{
    use RefreshDatabase;

    public function test_fx_recording_and_historical_resolution_use_exact_decimal_half_open_intervals(): void
    {
        Artisan::call('fx:record-rate', [
            'base' => 'USD', 'quote' => 'PKR', 'rate' => '278.123456789012',
            '--effective-from' => '2026-01-01T00:00:00Z', '--effective-until' => '2026-06-01T00:00:00Z',
            '--source' => 'manual',
        ]);
        Artisan::call('fx:record-rate', [
            'base' => 'USD', 'quote' => 'PKR', 'rate' => '280.500000000000',
            '--effective-from' => '2026-06-01T00:00:00Z', '--source' => 'manual',
        ]);

        $this->assertSame('278.123456789012', FxRateSnapshot::where('rate', '278.123456789012')->value('rate'));
        $resolver = app(FxRateSnapshotResolver::class);
        $this->assertSame('278.123456789012', $resolver->resolve('usd', 'pkr', Carbon::parse('2026-05-31T23:59:59Z'))->rate);
        $this->assertSame('280.500000000000', $resolver->resolve('USD', 'PKR', Carbon::parse('2026-06-01T00:00:00Z'))->rate);
    }

    public function test_managed_financialization_calculates_exact_pkr_fee_and_total(): void
    {
        $business = $this->business();
        $call = $this->pricedCall($business, '0.005400000000', BusinessAiSetting::PROVIDER_MODE_MANAGED, [
            'managed_fee_mode_snapshot' => 'global', 'managed_fee_percent_snapshot' => '10.000',
        ]);
        $fx = $this->fx('278.500000000000');

        app(AiProviderCallFinancializer::class)->financialize($call);
        $call->refresh();

        $this->assertSame('calculated', $call->financial_status);
        $this->assertSame($fx->id, $call->fx_rate_snapshot_id);
        $this->assertSame('1.503900000000', $call->provider_cost_pkr);
        $this->assertSame('0.150390000000', $call->managed_service_fee_pkr);
        $this->assertSame('1.654290000000', $call->billable_ai_total_pkr);
        $this->assertTrue($call->financial_breakdown['orderpilot_billable']);
    }

    public function test_custom_fee_wins_and_fee_snapshot_is_immutable(): void
    {
        $business = $this->business();
        BusinessAiBillingSetting::create(['business_id' => $business->id, 'managed_fee_mode' => 'custom', 'managed_fee_percent' => '8.500']);
        $call = $this->pricedCall($business, '1.000000000000', BusinessAiSetting::PROVIDER_MODE_MANAGED, [
            'managed_fee_mode_snapshot' => 'custom', 'managed_fee_percent_snapshot' => '8.500',
        ]);
        $this->fx('100.000000000000');
        app(AiProviderCallFinancializer::class)->financialize($call);
        $before = $call->refresh()->only(['managed_fee_percent_snapshot', 'managed_service_fee_pkr', 'billable_ai_total_pkr']);

        DB::table('system_settings')->where('key', PlatformSettingsService::MANAGED_AI_SERVICE_FEE_KEY)->update(['value' => json_encode(['percent' => '15.000'])]);
        BusinessAiBillingSetting::where('business_id', $business->id)->update(['managed_fee_mode' => 'global', 'managed_fee_percent' => null]);
        app(AiProviderCallFinancializer::class)->financialize($call->refresh());
        $this->assertSame($before, $call->refresh()->only(['managed_fee_percent_snapshot', 'managed_service_fee_pkr', 'billable_ai_total_pkr']));
    }

    public function test_missing_global_fee_keeps_provider_cost_internal_and_business_api_is_not_billable(): void
    {
        DB::table('system_settings')->where('key', PlatformSettingsService::MANAGED_AI_SERVICE_FEE_KEY)->delete();
        $managed = $this->pricedCall($this->business(), '1.000000000000', BusinessAiSetting::PROVIDER_MODE_MANAGED, [
            'managed_fee_mode_snapshot' => 'global', 'managed_fee_percent_snapshot' => null,
        ]);
        $this->fx('100.000000000000');
        app(AiProviderCallFinancializer::class)->financialize($managed);
        $this->assertSame('internal_only', $managed->refresh()->financial_status);
        $this->assertSame('100.000000000000', $managed->provider_cost_pkr);
        $this->assertSame('0.000000000000', $managed->managed_service_fee_pkr);
        $this->assertSame('0.000000000000', $managed->billable_ai_total_pkr);
        $this->assertFalse($managed->financial_breakdown['orderpilot_billable']);

        $byok = $this->pricedCall($this->business(), '1.000000000000', BusinessAiSetting::PROVIDER_MODE_BUSINESS_API, [
            'managed_fee_mode_snapshot' => 'not_applicable', 'managed_fee_percent_snapshot' => '0.000',
        ]);
        app(AiProviderCallFinancializer::class)->financialize($byok);
        $this->assertSame('not_billable', $byok->refresh()->financial_status);
        $this->assertSame('100.000000000000', $byok->provider_cost_pkr);
        $this->assertSame('0.000000000000', $byok->managed_service_fee_pkr);
        $this->assertSame('0.000000000000', $byok->billable_ai_total_pkr);
        $this->assertFalse($byok->financial_breakdown['orderpilot_billable']);
    }

    public function test_missing_fx_and_missing_provider_cost_fail_closed(): void
    {
        $business = $this->business();
        $missingFx = $this->pricedCall($business, '1.000000000000', BusinessAiSetting::PROVIDER_MODE_MANAGED, [
            'managed_fee_mode_snapshot' => 'global', 'managed_fee_percent_snapshot' => '10.000',
        ]);
        app(AiProviderCallFinancializer::class)->financialize($missingFx);
        $this->assertSame('unresolved_fx', $missingFx->refresh()->financial_status);
        $this->assertNull($missingFx->provider_cost_pkr);

        $noCost = AiProviderCall::create([
            'business_id' => $business->id, 'provider' => 'gemini', 'call_type' => 'generate_content',
            'requested_model' => 'gemini-3.6-flash', 'provider_mode' => 'managed', 'status' => 'success', 'cost_status' => 'unresolved',
            'financial_status' => 'pending', 'managed_fee_mode_snapshot' => 'global', 'managed_fee_percent_snapshot' => '10.000',
        ]);
        app(AiProviderCallFinancializer::class)->financialize($noCost);
        $this->assertSame('no_provider_cost', $noCost->refresh()->financial_status);
        $this->assertNull($noCost->provider_cost_pkr);
    }

    public function test_fx_rate_change_and_financialization_rerun_do_not_mutate_calculated_call(): void
    {
        $business = $this->business();
        $call = $this->pricedCall($business, '0.123456789012', BusinessAiSetting::PROVIDER_MODE_MANAGED, [
            'managed_fee_mode_snapshot' => 'global', 'managed_fee_percent_snapshot' => '10.000',
        ]);
        $firstFx = $this->fx('278.123456789012');
        app(AiProviderCallFinancializer::class)->financialize($call);
        $before = $call->refresh()->only(['fx_rate_snapshot_id', 'provider_cost_pkr', 'managed_service_fee_pkr', 'billable_ai_total_pkr', 'financial_status']);
        $this->fx('300.000000000000');
        app(AiProviderCallFinancializer::class)->financialize($call->refresh());
        $this->assertSame($before, $call->refresh()->only(['fx_rate_snapshot_id', 'provider_cost_pkr', 'managed_service_fee_pkr', 'billable_ai_total_pkr', 'financial_status']));
        $this->assertSame($firstFx->id, $call->fx_rate_snapshot_id);
    }

    public function test_runtime_pricing_and_financialization_failure_do_not_break_ai_response(): void
    {
        app(AiPricingCatalogSyncService::class)->sync();
        $business = $this->business();
        BusinessAiBillingSetting::create(['business_id' => $business->id, 'billing_type' => 'postpaid']);
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response([
            'modelVersion' => 'gemini-3.6-flash',
            'usageMetadata' => ['promptTokenCount' => 10, 'candidatesTokenCount' => 2, 'totalTokenCount' => 12],
            'candidates' => [['content' => ['parts' => [['text' => 'financial response']]]]],
        ], 200)]);

        $result = (new GeminiLlmClient('test-key', 'gemini-3.6-flash'))->generateContent([], [], null, new AiProviderCallContext($business->id));
        $call = AiProviderCall::latest()->firstOrFail();
        $this->assertSame('financial response', $result['text']);
        $this->assertSame('calculated', $call->cost_status);
        $this->assertSame('unresolved_fx', $call->financial_status);
        $this->assertSame('global', $call->managed_fee_mode_snapshot);
        $this->assertSame('10.000', $call->managed_fee_percent_snapshot);
    }

    public function test_many_micro_calls_sum_at_high_precision_without_paisa_rounding(): void
    {
        $business = $this->business();
        $this->fx('278.123456789012');
        $calls = [];
        for ($i = 0; $i < 3; $i++) {
            $calls[] = $this->pricedCall($business, '0.000000000001', BusinessAiSetting::PROVIDER_MODE_MANAGED, [
                'managed_fee_mode_snapshot' => 'global', 'managed_fee_percent_snapshot' => '0.000',
            ]);
            app(AiProviderCallFinancializer::class)->financialize($calls[$i]);
        }

        $sum = '0.000000000000';
        foreach ($calls as $call) {
            $sum = DecimalMath::add($sum, (string) $call->refresh()->provider_cost_pkr);
        }
        $this->assertSame('0.000000000834', $sum);
        $this->assertNotSame('0.00', $sum);
    }

    public function test_backfill_financializes_unresolved_fx_and_skips_immutable_rows(): void
    {
        $business = $this->business();
        $call = $this->pricedCall($business, '1.000000000000', BusinessAiSetting::PROVIDER_MODE_MANAGED, [
            'managed_fee_mode_snapshot' => 'global', 'managed_fee_percent_snapshot' => '10.000',
        ]);
        app(AiProviderCallFinancializer::class)->financialize($call);
        $this->assertSame('unresolved_fx', $call->refresh()->financial_status);
        $this->fx('200.000000000000');

        Artisan::call('ai:financialize-provider-calls');
        $call->refresh();
        $this->assertSame('calculated', $call->financial_status);
        $before = $call->only(['fx_rate_snapshot_id', 'billable_ai_total_pkr']);
        $this->fx('300.000000000000');
        Artisan::call('ai:financialize-provider-calls');
        $this->assertSame($before, $call->refresh()->only(['fx_rate_snapshot_id', 'billable_ai_total_pkr']));
    }

    private function business(): Business
    {
        return Business::create(['name' => 'Financial Test', 'slug' => 'financial-'.uniqid(), 'type' => 'restaurant', 'phone' => '+923001234567']);
    }

    private function fx(string $rate): FxRateSnapshot
    {
        return FxRateSnapshot::create([
            'base_currency' => 'USD', 'quote_currency' => 'PKR', 'rate' => $rate,
            'effective_from' => now()->subDay(), 'source' => 'manual', 'captured_at' => now(),
        ]);
    }

    /** @param array<string, mixed> $overrides */
    private function pricedCall(Business $business, string $usd, string $mode, array $overrides = []): AiProviderCall
    {
        return AiProviderCall::create(array_merge([
            'business_id' => $business->id, 'provider' => 'gemini', 'call_type' => 'generate_content',
            'provider_mode' => $mode, 'requested_model' => 'gemini-3.6-flash', 'actual_model' => 'gemini-3.6-flash',
            'status' => 'success', 'cost_status' => 'calculated', 'provider_cost_usd' => $usd,
            'financial_status' => 'pending', 'started_at' => now(), 'completed_at' => now(),
        ], $overrides));
    }
}
