<?php

namespace Tests\Feature;

use App\Models\AiProviderCall;
use App\Models\Business;
use App\Models\BusinessAiSetting;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class AiCostReadContractTest extends TestCase
{
    use RefreshDatabase;

    private function createBusiness(string $name = 'Pizza Pilot'): Business
    {
        return Business::create([
            'name' => $name,
            'slug' => Str::slug($name).'-'.Str::random(6),
            'phone' => '+92300'.rand(1000000, 9999999),
            'status' => 'active',
            'currency' => 'PKR',
            'timezone' => 'Asia/Karachi',
            'ai_enabled' => true,
        ]);
    }

    public function test_default_overview_window_includes_calls_recorded_in_the_current_second(): void
    {
        $admin = User::factory()->create(['is_superadmin' => true]);
        $business = $this->createBusiness();

        // Mid-second: created_at and the query bindings are both whole-second, so a call made "now" shares the request's second.
        Carbon::setTestNow(Carbon::parse('2026-08-10T10:00:00.500000Z'));
        try {
            AiProviderCall::create([
                'business_id' => $business->id,
                'provider' => 'gemini',
                'provider_mode' => 'managed',
                'call_type' => 'generate_content',
                'requested_model' => 'gemini-1.5-flash',
                'status' => 'success',
                'metering_state' => 'finalized',
                'cost_status' => 'calculated',
                'provider_cost_usd' => '1.000000000000',
                'provider_cost_pkr' => '280.000000000000',
                'started_at' => now(),
                'completed_at' => now(),
            ]);

            $response = $this->actingAs($admin)->getJson('/api/v1/superadmin/ai/overview');
            $response->assertOk();
            $this->assertSame(1, $response->json('data.calls.total'));
            $this->assertSame(1, $response->json('data.provider_costs.calculated_call_count'));
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_overview_provider_costs_separates_managed_byok_and_unclassified_costs(): void
    {
        $admin = User::factory()->create(['is_superadmin' => true]);
        $business = $this->createBusiness();

        // 1. Managed call (finalized, calculated)
        AiProviderCall::create([
            'business_id' => $business->id,
            'provider' => 'gemini',
            'provider_mode' => 'managed',
            'call_type' => 'generate_content',
            'requested_model' => 'gemini-1.5-flash',
            'actual_model' => 'gemini-1.5-flash',
            'status' => 'success',
            'metering_state' => 'finalized',
            'cost_status' => 'calculated',
            'provider_cost_usd' => '1.000000000000',
            'provider_cost_pkr' => '280.000000000000',
            'input_tokens' => 100,
            'output_tokens' => 200,
            'total_tokens' => 300,
            'started_at' => now(),
            'completed_at' => now(),
        ])->forceFill(['created_at' => now()->subDays(2)])->save();

        // 2. BYOK call (finalized, calculated)
        AiProviderCall::create([
            'business_id' => $business->id,
            'provider' => 'gemini',
            'provider_mode' => 'business_api',
            'call_type' => 'generate_content',
            'requested_model' => 'gemini-1.5-flash',
            'actual_model' => 'gemini-1.5-flash',
            'status' => 'success',
            'metering_state' => 'finalized',
            'cost_status' => 'calculated',
            'provider_cost_usd' => '0.500000000000',
            'provider_cost_pkr' => '140.000000000000',
            'input_tokens' => 50,
            'output_tokens' => 100,
            'total_tokens' => 150,
            'started_at' => now(),
            'completed_at' => now(),
        ])->forceFill(['created_at' => now()->subDays(2)])->save();

        // 3. Unclassified historical call (null provider_mode, finalized, calculated)
        AiProviderCall::create([
            'business_id' => $business->id,
            'provider' => 'gemini',
            'provider_mode' => null,
            'call_type' => 'generate_content',
            'requested_model' => 'gemini-1.5-flash',
            'actual_model' => 'gemini-1.5-flash',
            'status' => 'success',
            'metering_state' => 'finalized',
            'cost_status' => 'calculated',
            'provider_cost_usd' => '0.250000000000',
            'provider_cost_pkr' => '70.000000000000',
            'input_tokens' => 20,
            'output_tokens' => 40,
            'total_tokens' => 60,
            'started_at' => now(),
            'completed_at' => now(),
        ])->forceFill(['created_at' => now()->subDays(2)])->save();

        // 4. Unresolved call (pending cost)
        AiProviderCall::create([
            'business_id' => $business->id,
            'provider' => 'gemini',
            'provider_mode' => 'managed',
            'call_type' => 'generate_content',
            'requested_model' => 'gemini-1.5-flash',
            'actual_model' => 'gemini-1.5-flash',
            'status' => 'success',
            'metering_state' => 'finalized',
            'cost_status' => 'pending',
            'provider_cost_usd' => null,
            'provider_cost_pkr' => null,
            'started_at' => now(),
            'completed_at' => now(),
        ])->forceFill(['created_at' => now()->subDays(2)])->save();

        // 5. Incomplete metering call (incomplete metering state)
        AiProviderCall::create([
            'business_id' => $business->id,
            'provider' => 'gemini',
            'provider_mode' => 'managed',
            'call_type' => 'generate_content',
            'requested_model' => 'gemini-1.5-flash',
            'actual_model' => 'gemini-1.5-flash',
            'status' => 'failed',
            'metering_state' => 'incomplete',
            'cost_status' => 'unresolved',
            'provider_cost_usd' => null,
            'provider_cost_pkr' => null,
            'started_at' => now(),
            'completed_at' => now(),
        ])->forceFill(['created_at' => now()->subDays(2)])->save();

        $response = $this->actingAs($admin)->getJson('/api/v1/superadmin/ai/overview');
        $response->assertOk();

        // Backward compatibility checks
        $response->assertJsonStructure([
            'data' => [
                'period',
                'calls' => ['total', 'successful', 'failed', 'fallbacks', 'incomplete_metering'],
                'tokens' => ['input', 'output', 'thinking', 'cached', 'audio'],
                'internal_provider_cost' => ['usd', 'pkr'],
                'provider_costs' => [
                    'total' => ['usd', 'pkr'],
                    'managed' => ['usd', 'pkr'],
                    'byok' => ['usd', 'pkr'],
                    'unclassified' => ['usd', 'pkr'],
                    'calculated_call_count',
                    'unresolved_call_count',
                ],
                'unresolved_cost_calls',
                'latency_ms',
            ],
        ]);

        // Prove managed cost includes ONLY provider_mode=managed (1.00 USD / 280 PKR)
        $this->assertSame('1.000000000000', $response->json('data.provider_costs.managed.usd.amount'));
        $this->assertSame('280.000000000000', $response->json('data.provider_costs.managed.pkr.amount'));
        $this->assertSame(28000, $response->json('data.provider_costs.managed.pkr.display_minor'));

        // Prove BYOK metered cost includes ONLY provider_mode=business_api (0.50 USD / 140 PKR)
        $this->assertSame('0.500000000000', $response->json('data.provider_costs.byok.usd.amount'));
        $this->assertSame('140.000000000000', $response->json('data.provider_costs.byok.pkr.amount'));
        $this->assertSame(14000, $response->json('data.provider_costs.byok.pkr.display_minor'));

        // Prove unclassified historical row is kept separate (0.25 USD / 70 PKR)
        $this->assertSame('0.250000000000', $response->json('data.provider_costs.unclassified.usd.amount'));
        $this->assertSame('70.000000000000', $response->json('data.provider_costs.unclassified.pkr.amount'));

        // Prove total includes all calculated finalized provider costs: 1.00 + 0.50 + 0.25 = 1.75 USD (490 PKR)
        $this->assertSame('1.750000000000', $response->json('data.provider_costs.total.usd.amount'));
        $this->assertSame('490.000000000000', $response->json('data.provider_costs.total.pkr.amount'));
        $this->assertSame(49000, $response->json('data.provider_costs.total.pkr.display_minor'));

        // Legacy internal_provider_cost matches total for backward compatibility
        $this->assertSame('1.750000000000', $response->json('data.internal_provider_cost.usd.amount'));
        $this->assertSame('490.000000000000', $response->json('data.internal_provider_cost.pkr.amount'));

        // Calculated call count is 3
        $this->assertSame(3, $response->json('data.provider_costs.calculated_call_count'));

        // Unresolved calls (2 calls: 1 pending cost + 1 incomplete metering)
        $this->assertSame(2, $response->json('data.provider_costs.unresolved_call_count'));
        $this->assertSame(2, $response->json('data.unresolved_cost_calls'));
    }

    public function test_overview_date_period_applies_half_open_boundaries_consistently(): void
    {
        $admin = User::factory()->create(['is_superadmin' => true]);
        $business = $this->createBusiness();

        $from = Carbon::parse('2026-06-01T00:00:00Z');
        $to = Carbon::parse('2026-07-01T00:00:00Z');

        // Call before period
        AiProviderCall::create([
            'business_id' => $business->id,
            'provider' => 'gemini',
            'provider_mode' => 'managed',
            'call_type' => 'generate_content',
            'requested_model' => 'gemini-1.5-flash',
            'status' => 'success',
            'metering_state' => 'finalized',
            'cost_status' => 'calculated',
            'provider_cost_usd' => '1.000000000000',
            'provider_cost_pkr' => '280.000000000000',
            'started_at' => $from->copy()->subSecond(),
            'completed_at' => $from->copy()->subSecond(),
        ])->forceFill(['created_at' => $from->copy()->subSecond()])->save();

        // Call exactly at start boundary [inclusive)
        AiProviderCall::create([
            'business_id' => $business->id,
            'provider' => 'gemini',
            'provider_mode' => 'managed',
            'call_type' => 'generate_content',
            'requested_model' => 'gemini-1.5-flash',
            'status' => 'success',
            'metering_state' => 'finalized',
            'cost_status' => 'calculated',
            'provider_cost_usd' => '2.000000000000',
            'provider_cost_pkr' => '560.000000000000',
            'started_at' => $from,
            'completed_at' => $from,
        ])->forceFill(['created_at' => $from])->save();

        // Call inside period
        AiProviderCall::create([
            'business_id' => $business->id,
            'provider' => 'gemini',
            'provider_mode' => 'managed',
            'call_type' => 'generate_content',
            'requested_model' => 'gemini-1.5-flash',
            'status' => 'success',
            'metering_state' => 'finalized',
            'cost_status' => 'calculated',
            'provider_cost_usd' => '3.000000000000',
            'provider_cost_pkr' => '840.000000000000',
            'started_at' => $from->copy()->addDays(15),
            'completed_at' => $from->copy()->addDays(15),
        ])->forceFill(['created_at' => $from->copy()->addDays(15)])->save();

        // Call exactly at end boundary (exclusive)
        AiProviderCall::create([
            'business_id' => $business->id,
            'provider' => 'gemini',
            'provider_mode' => 'managed',
            'call_type' => 'generate_content',
            'requested_model' => 'gemini-1.5-flash',
            'status' => 'success',
            'metering_state' => 'finalized',
            'cost_status' => 'calculated',
            'provider_cost_usd' => '4.000000000000',
            'provider_cost_pkr' => '1120.000000000000',
            'started_at' => $to,
            'completed_at' => $to,
        ])->forceFill(['created_at' => $to])->save();

        $response = $this->actingAs($admin)->getJson('/api/v1/superadmin/ai/overview?date_from=2026-06-01T00:00:00Z&date_to=2026-07-01T00:00:00Z');
        $response->assertOk();

        // Only calls 2 and 3 should be counted: 2.00 + 3.00 = 5.00 USD (1400 PKR)
        $this->assertSame('5.000000000000', $response->json('data.provider_costs.managed.usd.amount'));
        $this->assertSame('1400.000000000000', $response->json('data.provider_costs.managed.pkr.amount'));
        $this->assertSame(2, $response->json('data.provider_costs.calculated_call_count'));
    }

    public function test_businesses_cost_breakdown_uses_historical_call_provider_mode_not_current_setting(): void
    {
        $admin = User::factory()->create(['is_superadmin' => true]);

        // Business currently configured as BYOK (business_api)
        $business = $this->createBusiness();
        BusinessAiSetting::create([
            'business_id' => $business->id,
            'provider' => 'gemini',
            'provider_mode' => 'business_api',
            'connection_status' => 'verified',
        ]);

        // Call 1 was historically made under managed mode
        AiProviderCall::create([
            'business_id' => $business->id,
            'provider' => 'gemini',
            'provider_mode' => 'managed',
            'call_type' => 'generate_content',
            'requested_model' => 'gemini-1.5-flash',
            'status' => 'success',
            'metering_state' => 'finalized',
            'cost_status' => 'calculated',
            'provider_cost_usd' => '2.000000000000',
            'provider_cost_pkr' => '560.000000000000',
            'input_tokens' => 10,
            'output_tokens' => 20,
            'total_tokens' => 30,
            'started_at' => now(),
            'completed_at' => now(),
        ])->forceFill(['created_at' => now()->subDay()])->save();

        // Call 2 was historically made under BYOK mode
        AiProviderCall::create([
            'business_id' => $business->id,
            'provider' => 'gemini',
            'provider_mode' => 'business_api',
            'call_type' => 'generate_content',
            'requested_model' => 'gemini-1.5-flash',
            'status' => 'success',
            'metering_state' => 'finalized',
            'cost_status' => 'calculated',
            'provider_cost_usd' => '1.000000000000',
            'provider_cost_pkr' => '280.000000000000',
            'input_tokens' => 5,
            'output_tokens' => 10,
            'total_tokens' => 15,
            'started_at' => now(),
            'completed_at' => now(),
        ])->forceFill(['created_at' => now()->subDay()])->save();

        // Call 3 was unresolved
        AiProviderCall::create([
            'business_id' => $business->id,
            'provider' => 'gemini',
            'provider_mode' => 'business_api',
            'call_type' => 'generate_content',
            'requested_model' => 'gemini-1.5-flash',
            'status' => 'failed',
            'metering_state' => 'incomplete',
            'cost_status' => 'unresolved',
            'provider_cost_usd' => null,
            'provider_cost_pkr' => null,
            'started_at' => now(),
            'completed_at' => now(),
        ])->forceFill(['created_at' => now()->subDay()])->save();

        $response = $this->actingAs($admin)->getJson('/api/v1/superadmin/ai/businesses');
        $response->assertOk();

        $item = collect($response->json('data'))->firstWhere('id', $business->id);
        $this->assertNotNull($item);

        // Current setting shows business_api in operational metadata
        $this->assertSame('business_api', $item['provider_mode']);

        // Historical cost breakdown reflects CALL's provider mode:
        // Managed call = 560 PKR, 2 USD
        $this->assertSame('2.000000000000', $item['provider_costs']['managed']['usd']['amount']);
        $this->assertSame('560.000000000000', $item['provider_costs']['managed']['pkr']['amount']);
        $this->assertSame(56000, $item['provider_costs']['managed']['pkr']['display_minor']);
        $this->assertSame(0, $item['provider_costs']['managed']['pkr_unconverted_call_count']);

        // BYOK call = 280 PKR, 1 USD
        $this->assertSame('1.000000000000', $item['provider_costs']['byok']['usd']['amount']);
        $this->assertSame('280.000000000000', $item['provider_costs']['byok']['pkr']['amount']);
        $this->assertSame(28000, $item['provider_costs']['byok']['pkr']['display_minor']);
        $this->assertSame(0, $item['provider_costs']['byok']['pkr_unconverted_call_count']);

        // Total calculated cost = 560 + 280 = 840 PKR, 3 USD
        $this->assertSame('3.000000000000', $item['provider_costs']['total']['usd']['amount']);
        $this->assertSame('840.000000000000', $item['provider_costs']['total']['pkr']['amount']);
        $this->assertSame(84000, $item['provider_costs']['total']['pkr']['display_minor']);
        $this->assertSame('840.000000000000', $item['provider_cost']['amount']);
        $this->assertSame(0, $item['pkr_unconverted_call_count']);

        // Unresolved calls = 1
        $this->assertSame(1, $item['unresolved_cost_calls']);
    }

    public function test_businesses_server_side_sorting_by_costs_and_calls(): void
    {
        $admin = User::factory()->create(['is_superadmin' => true]);

        $b1 = $this->createBusiness('Alpha Restaurant');
        $b2 = $this->createBusiness('Beta Restaurant');
        $b3 = $this->createBusiness('Gamma Restaurant');

        // B1: 1 call, 0.35 USD, 100 PKR managed
        AiProviderCall::create([
            'business_id' => $b1->id,
            'provider' => 'gemini',
            'provider_mode' => 'managed',
            'call_type' => 'generate_content',
            'requested_model' => 'gemini-1.5-flash',
            'status' => 'success',
            'metering_state' => 'finalized',
            'cost_status' => 'calculated',
            'provider_cost_usd' => '0.350000000000',
            'provider_cost_pkr' => '100.000000000000',
            'started_at' => now(),
            'completed_at' => now(),
        ])->forceFill(['created_at' => now()->subDay()])->save();

        // B2: 3 calls, 0.60 USD each (1.80 USD total), 500 PKR managed
        for ($i = 0; $i < 3; $i++) {
            AiProviderCall::create([
                'business_id' => $b2->id,
                'provider' => 'gemini',
                'provider_mode' => 'managed',
                'call_type' => 'generate_content',
                'requested_model' => 'gemini-1.5-flash',
                'status' => 'success',
                'metering_state' => 'finalized',
                'cost_status' => 'calculated',
                'provider_cost_usd' => '0.600000000000',
                'provider_cost_pkr' => '166.666666666666',
                'started_at' => now(),
                'completed_at' => now(),
            ])->forceFill(['created_at' => now()->subDay()])->save();
        }

        // B3: 1 call, 2.00 USD, provider_cost_pkr IS NULL (pending FX)
        // If sorting were by PKR, B3 would be 0 and fall to the bottom.
        // But since sorting is by authoritative provider_cost_usd, B3 (2.00 USD) > B2 (1.80 USD) > B1 (0.35 USD).
        AiProviderCall::create([
            'business_id' => $b3->id,
            'provider' => 'gemini',
            'provider_mode' => 'managed',
            'call_type' => 'generate_content',
            'requested_model' => 'gemini-1.5-flash',
            'status' => 'success',
            'metering_state' => 'finalized',
            'cost_status' => 'calculated',
            'provider_cost_usd' => '2.000000000000',
            'provider_cost_pkr' => null,
            'started_at' => now(),
            'completed_at' => now(),
        ])->forceFill(['created_at' => now()->subDay()])->save();

        // Sort by managed_cost desc -> B3 (2.00 USD) should be first, B2 second, B1 third
        $resCostDesc = $this->actingAs($admin)->getJson('/api/v1/superadmin/ai/businesses?sort=managed_cost&direction=desc');
        $resCostDesc->assertOk();
        $this->assertSame($b3->id, $resCostDesc->json('data.0.id'));
        $this->assertSame($b2->id, $resCostDesc->json('data.1.id'));
        $this->assertSame($b1->id, $resCostDesc->json('data.2.id'));

        // Sort by managed_cost asc -> B1 should be first, then B2, then B3
        $resCostAsc = $this->actingAs($admin)->getJson('/api/v1/superadmin/ai/businesses?sort=managed_cost&direction=asc');
        $resCostAsc->assertOk();
        $this->assertSame($b1->id, $resCostAsc->json('data.0.id'));
        $this->assertSame($b2->id, $resCostAsc->json('data.1.id'));
        $this->assertSame($b3->id, $resCostAsc->json('data.2.id'));

        // Sort by total_cost desc -> B3 should be first
        $resTotalDesc = $this->actingAs($admin)->getJson('/api/v1/superadmin/ai/businesses?sort=total_cost&direction=desc');
        $resTotalDesc->assertOk();
        $this->assertSame($b3->id, $resTotalDesc->json('data.0.id'));

        // Sort by name asc
        $resNameAsc = $this->actingAs($admin)->getJson('/api/v1/superadmin/ai/businesses?sort=name&direction=asc');
        $resNameAsc->assertOk();
        $this->assertSame('Alpha Restaurant', $resNameAsc->json('data.0.name'));
    }

    public function test_switching_current_restaurant_configuration_does_not_rewrite_historical_cost_classification(): void
    {
        $admin = User::factory()->create(['is_superadmin' => true]);
        $business = $this->createBusiness('Switching Cafe');

        $setting = BusinessAiSetting::create([
            'business_id' => $business->id,
            'provider' => 'gemini',
            'provider_mode' => 'managed',
            'connection_status' => 'operational',
        ]);

        // 1 Managed call recorded when restaurant was managed
        AiProviderCall::create([
            'business_id' => $business->id,
            'provider' => 'gemini',
            'provider_mode' => 'managed',
            'call_type' => 'generate_content',
            'requested_model' => 'gemini-1.5-flash',
            'status' => 'success',
            'metering_state' => 'finalized',
            'cost_status' => 'calculated',
            'provider_cost_usd' => '1.500000000000',
            'provider_cost_pkr' => '420.000000000000',
            'started_at' => now(),
            'completed_at' => now(),
        ])->forceFill(['created_at' => now()->subDay()])->save();

        // Check before switch: managed = 420, byok = 0
        $resBefore = $this->actingAs($admin)->getJson('/api/v1/superadmin/ai/businesses');
        $itemBefore = collect($resBefore->json('data'))->firstWhere('id', $business->id);
        $this->assertSame('420.000000000000', $itemBefore['provider_costs']['managed']['pkr']['amount']);
        $this->assertSame('0.000000000000', $itemBefore['provider_costs']['byok']['pkr']['amount']);

        // Now restaurant switches to BYOK
        $setting->update(['provider_mode' => 'business_api']);

        // Record a BYOK call
        AiProviderCall::create([
            'business_id' => $business->id,
            'provider' => 'gemini',
            'provider_mode' => 'business_api',
            'call_type' => 'generate_content',
            'requested_model' => 'gemini-1.5-flash',
            'status' => 'success',
            'metering_state' => 'finalized',
            'cost_status' => 'calculated',
            'provider_cost_usd' => '0.800000000000',
            'provider_cost_pkr' => '224.000000000000',
            'started_at' => now(),
            'completed_at' => now(),
        ])->forceFill(['created_at' => now()->subHours(2)])->save();

        // Check after switch: managed stays 420, byok is 224, total is 644
        $resAfter = $this->actingAs($admin)->getJson('/api/v1/superadmin/ai/businesses');
        $itemAfter = collect($resAfter->json('data'))->firstWhere('id', $business->id);

        $this->assertSame('business_api', $itemAfter['provider_mode']); // current setting
        $this->assertSame('420.000000000000', $itemAfter['provider_costs']['managed']['pkr']['amount']);
        $this->assertSame('224.000000000000', $itemAfter['provider_costs']['byok']['pkr']['amount']);
        $this->assertSame('644.000000000000', $itemAfter['provider_costs']['total']['pkr']['amount']);
    }

    public function test_no_usage_cost_status_contributes_zero_and_is_not_counted_as_unresolved_or_incomplete_metering(): void
    {
        $admin = User::factory()->create(['is_superadmin' => true]);
        $bizClean = $this->createBusiness('Clean Zero Usage');
        $bizUnresolved = $this->createBusiness('Unresolved Biz');

        // 1. Finalized call with zero billable usage (legitimate cost_status = no_usage)
        AiProviderCall::create([
            'business_id' => $bizClean->id,
            'provider' => 'gemini',
            'provider_mode' => 'managed',
            'call_type' => 'generate_content',
            'requested_model' => 'gemini-1.5-flash',
            'status' => 'success',
            'metering_state' => 'finalized',
            'cost_status' => 'no_usage',
            'provider_cost_usd' => null,
            'provider_cost_pkr' => null,
            'input_tokens' => 0,
            'output_tokens' => 0,
            'total_tokens' => 0,
            'started_at' => now()->subHour(),
            'completed_at' => now()->subHour(),
        ])->forceFill(['created_at' => now()->subHour()])->save();

        // 2. Calculated call with real cost
        AiProviderCall::create([
            'business_id' => $bizClean->id,
            'provider' => 'gemini',
            'provider_mode' => 'managed',
            'call_type' => 'generate_content',
            'requested_model' => 'gemini-1.5-flash',
            'status' => 'success',
            'metering_state' => 'finalized',
            'cost_status' => 'calculated',
            'provider_cost_usd' => '1.000000000000',
            'provider_cost_pkr' => '280.000000000000',
            'input_tokens' => 100,
            'output_tokens' => 100,
            'total_tokens' => 200,
            'started_at' => now()->subHour(),
            'completed_at' => now()->subHour(),
        ])->forceFill(['created_at' => now()->subHour()])->save();

        // 3. Genuinely unresolved call (cost_status = unresolved)
        AiProviderCall::create([
            'business_id' => $bizUnresolved->id,
            'provider' => 'gemini',
            'provider_mode' => 'managed',
            'call_type' => 'generate_content',
            'requested_model' => 'gemini-1.5-flash',
            'status' => 'success',
            'metering_state' => 'finalized',
            'cost_status' => 'unresolved',
            'provider_cost_usd' => null,
            'provider_cost_pkr' => null,
            'started_at' => now()->subHour(),
            'completed_at' => now()->subHour(),
        ])->forceFill(['created_at' => now()->subHour()])->save();

        // 4. Incomplete metering call (metering_state = incomplete)
        AiProviderCall::create([
            'business_id' => $bizUnresolved->id,
            'provider' => 'gemini',
            'provider_mode' => 'managed',
            'call_type' => 'generate_content',
            'requested_model' => 'gemini-1.5-flash',
            'status' => 'failed',
            'metering_state' => 'incomplete',
            'cost_status' => 'pending',
            'provider_cost_usd' => null,
            'provider_cost_pkr' => null,
            'started_at' => now()->subHour(),
            'completed_at' => now()->subHour(),
        ])->forceFill(['created_at' => now()->subHour()])->save();

        // Overview Check
        $overviewRes = $this->actingAs($admin)->getJson('/api/v1/superadmin/ai/overview');
        $overviewRes->assertOk();
        $costs = $overviewRes->json('data.provider_costs');

        // Total should only be the calculated call (280 PKR, 1 USD), no_usage contributed Rs 0
        $this->assertSame('280.000000000000', $costs['total']['pkr']['amount']);
        $this->assertSame('1.000000000000', $costs['total']['usd']['amount']);
        $this->assertSame(1, $costs['calculated_call_count']);

        // Unresolved count must be 2 (the 1 unresolved cost status + 1 incomplete metering), NOT 3 (no_usage excluded)
        $this->assertSame(2, $costs['unresolved_call_count']);
        $this->assertSame(2, $overviewRes->json('data.unresolved_cost_calls'));

        // Incomplete metering count must be 1, NOT 2 (finalized no_usage call is not incomplete)
        $this->assertSame(1, $overviewRes->json('data.calls.incomplete_metering'));

        // Businesses Check
        $bizRes = $this->actingAs($admin)->getJson('/api/v1/superadmin/ai/businesses');
        $bizRes->assertOk();
        $cleanItem = collect($bizRes->json('data'))->firstWhere('id', $bizClean->id);
        $unresolvedItem = collect($bizRes->json('data'))->firstWhere('id', $bizUnresolved->id);

        // Clean business: 2 calls, 1 calculated (280 PKR), 1 no_usage (0 PKR), unresolved_cost_calls = 0
        $this->assertSame(2, $cleanItem['calls']);
        $this->assertSame('280.000000000000', $cleanItem['provider_costs']['total']['pkr']['amount']);
        $this->assertSame(0, $cleanItem['unresolved_cost_calls']);
        $this->assertSame(0, $cleanItem['pkr_unconverted_call_count']);

        // Unresolved business: 2 calls, 0 calculated cost, unresolved_cost_calls = 2
        $this->assertSame(2, $unresolvedItem['calls']);
        $this->assertSame('0.000000000000', $unresolvedItem['provider_costs']['total']['pkr']['amount']);
        $this->assertSame(2, $unresolvedItem['unresolved_cost_calls']);
        $this->assertSame(0, $unresolvedItem['pkr_unconverted_call_count']);
    }

    public function test_fx_unconverted_calls_render_authoritative_usd_with_null_pkr_and_do_not_inflate_unresolved(): void
    {
        $admin = User::factory()->create(['is_superadmin' => true]);
        $businessManaged = $this->createBusiness('Managed FX Pending Biz');
        $businessByok = $this->createBusiness('BYOK Mixed Biz');

        // 1. Managed call with known USD but null PKR (e.g. unresolved_fx)
        AiProviderCall::create([
            'business_id' => $businessManaged->id,
            'provider' => 'gemini',
            'provider_mode' => 'managed',
            'call_type' => 'generate_content',
            'requested_model' => 'gemini-1.5-flash',
            'status' => 'success',
            'metering_state' => 'finalized',
            'cost_status' => 'calculated',
            'provider_cost_usd' => '2.500000000000',
            'provider_cost_pkr' => null,
            'financial_status' => 'unresolved_fx',
            'input_tokens' => 200,
            'output_tokens' => 300,
            'total_tokens' => 500,
            'started_at' => now()->subDay(),
            'completed_at' => now()->subDay(),
        ])->forceFill(['created_at' => now()->subDay()])->save();

        // 2. BusinessByok Mixed case:
        // Call A: calculated with PKR
        AiProviderCall::create([
            'business_id' => $businessByok->id,
            'provider' => 'gemini',
            'provider_mode' => 'business_api',
            'call_type' => 'generate_content',
            'requested_model' => 'gemini-1.5-flash',
            'status' => 'success',
            'metering_state' => 'finalized',
            'cost_status' => 'calculated',
            'provider_cost_usd' => '1.000000000000',
            'provider_cost_pkr' => '280.000000000000',
            'financial_status' => 'financialized',
            'input_tokens' => 100,
            'output_tokens' => 100,
            'total_tokens' => 200,
            'started_at' => now()->subDay(),
            'completed_at' => now()->subDay(),
        ])->forceFill(['created_at' => now()->subDay()])->save();

        // Call B: calculated WITHOUT PKR (unconverted)
        AiProviderCall::create([
            'business_id' => $businessByok->id,
            'provider' => 'gemini',
            'provider_mode' => 'business_api',
            'call_type' => 'generate_content',
            'requested_model' => 'gemini-1.5-flash',
            'status' => 'success',
            'metering_state' => 'finalized',
            'cost_status' => 'calculated',
            'provider_cost_usd' => '0.500000000000',
            'provider_cost_pkr' => null,
            'financial_status' => 'unresolved_fx',
            'input_tokens' => 50,
            'output_tokens' => 50,
            'total_tokens' => 100,
            'started_at' => now()->subDay(),
            'completed_at' => now()->subDay(),
        ])->forceFill(['created_at' => now()->subDay()])->save();

        // 3. Clean no_usage call on businessManaged
        AiProviderCall::create([
            'business_id' => $businessManaged->id,
            'provider' => 'gemini',
            'provider_mode' => 'managed',
            'call_type' => 'generate_content',
            'requested_model' => 'gemini-1.5-flash',
            'status' => 'success',
            'metering_state' => 'finalized',
            'cost_status' => 'no_usage',
            'provider_cost_usd' => null,
            'provider_cost_pkr' => null,
            'started_at' => now()->subDay(),
            'completed_at' => now()->subDay(),
        ])->forceFill(['created_at' => now()->subDay()])->save();

        // 4. Truly unresolved call on businessManaged
        AiProviderCall::create([
            'business_id' => $businessManaged->id,
            'provider' => 'gemini',
            'provider_mode' => 'managed',
            'call_type' => 'generate_content',
            'requested_model' => 'gemini-1.5-flash',
            'status' => 'failed',
            'metering_state' => 'incomplete',
            'cost_status' => 'unresolved',
            'provider_cost_usd' => null,
            'provider_cost_pkr' => null,
            'started_at' => now()->subDay(),
            'completed_at' => now()->subDay(),
        ])->forceFill(['created_at' => now()->subDay()])->save();

        // Check Overview
        $overviewRes = $this->actingAs($admin)->getJson('/api/v1/superadmin/ai/overview');
        $overviewRes->assertOk();
        $costs = $overviewRes->json('data.provider_costs');

        // USD total includes ALL 3 calculated calls: 2.50 + 1.00 + 0.50 = 4.00 USD
        $this->assertSame('4.000000000000', $costs['total']['usd']['amount']);

        // Since 2 calls lack PKR, overall PKR total MUST be null (never a partial Rs 280.00 or Rs 0.00)
        $this->assertNull($costs['total']['pkr']);
        $this->assertSame(2, $costs['total']['pkr_unconverted_call_count']);
        $this->assertSame(2, $costs['pkr_unconverted_call_count']);

        // Managed segment: USD = 2.50, PKR = null, unconverted = 1
        $this->assertSame('2.500000000000', $costs['managed']['usd']['amount']);
        $this->assertNull($costs['managed']['pkr']);
        $this->assertSame(1, $costs['managed']['pkr_unconverted_call_count']);

        // BYOK segment (mixed case): USD = 1.50, PKR = null (NOT partial 280), unconverted = 1
        $this->assertSame('1.500000000000', $costs['byok']['usd']['amount']);
        $this->assertNull($costs['byok']['pkr']);
        $this->assertSame(1, $costs['byok']['pkr_unconverted_call_count']);

        // Calculated call count is exactly 3
        $this->assertSame(3, $costs['calculated_call_count']);

        // Unresolved count must be exactly 1 (the incomplete/unresolved call).
        // It must NOT increment merely because PKR conversion is pending.
        $this->assertSame(1, $costs['unresolved_call_count']);
        $this->assertSame(1, $overviewRes->json('data.unresolved_cost_calls'));

        // Check Businesses Endpoint
        $bizRes = $this->actingAs($admin)->getJson('/api/v1/superadmin/ai/businesses');
        $bizRes->assertOk();

        $managedItem = collect($bizRes->json('data'))->firstWhere('id', $businessManaged->id);
        $byokItem = collect($bizRes->json('data'))->firstWhere('id', $businessByok->id);

        // Managed Biz:
        // USD total = 2.50, PKR = null
        $this->assertSame('2.500000000000', $managedItem['provider_costs']['managed']['usd']['amount']);
        $this->assertNull($managedItem['provider_costs']['managed']['pkr']);
        $this->assertSame(1, $managedItem['provider_costs']['managed']['pkr_unconverted_call_count']);
        $this->assertNull($managedItem['provider_costs']['total']['pkr']);
        $this->assertNull($managedItem['provider_cost']);
        $this->assertSame(1, $managedItem['pkr_unconverted_call_count']);
        // Unresolved calls = 1 (truly unresolved only; no_usage and unconverted-fx excluded)
        $this->assertSame(1, $managedItem['unresolved_cost_calls']);

        // BYOK Mixed Biz:
        // USD total = 1.50 (1.00 + 0.50), PKR = null (not partial 280)
        $this->assertSame('1.500000000000', $byokItem['provider_costs']['byok']['usd']['amount']);
        $this->assertNull($byokItem['provider_costs']['byok']['pkr']);
        $this->assertSame(1, $byokItem['provider_costs']['byok']['pkr_unconverted_call_count']);
        $this->assertNull($byokItem['provider_costs']['total']['pkr']);
        $this->assertSame(1, $byokItem['pkr_unconverted_call_count']);
        $this->assertSame(0, $byokItem['unresolved_cost_calls']);
    }
}
