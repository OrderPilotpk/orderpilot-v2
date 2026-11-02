<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\BusinessHour;
use App\Models\BusinessMember;
use App\Models\User;
use App\Services\BusinessOperatingHoursService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class StateConvergenceAndEntitlementTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Requirement A: Signup with configured default plan persists businesses.plan.
     */
    public function test_signup_with_configured_default_plan_persists_plan_column(): void
    {
        DB::table('system_settings')->updateOrInsert(
            ['key' => 'platform_settings'],
            ['value' => json_encode([
                'defaults' => [
                    'defaultPlan' => 'Pro',
                    'defaultCurrency' => 'PKR',
                    'defaultTimezone' => 'Asia/Karachi',
                ],
            ])]
        );

        $response = $this->postJson('/api/v1/auth/signup', [
            'name' => 'John Pro',
            'email' => 'pro@example.com',
            'password' => 'Password123!',
            'business_name' => 'Pro Restaurant',
            'business_type' => 'restaurant',
            'address' => 'Plot 10, Auto Bhan Road, Latifabad, Hyderabad',
            'phone' => '+923120000001',
        ]);

        $response->assertStatus(201);

        $business = Business::where('name', 'Pro Restaurant')->first();
        $this->assertNotNull($business);
        $this->assertSame('Pro', $business->plan);
        $this->assertDatabaseHas('businesses', [
            'id' => $business->id,
            'plan' => 'Pro',
        ]);
    }

    /**
     * Requirement B: Signup without configured default plan keeps plan null and AI entitlement false.
     */
    public function test_signup_without_configured_default_plan_leaves_plan_null(): void
    {
        DB::table('system_settings')->where('key', 'platform_settings')->delete();

        $response = $this->postJson('/api/v1/auth/signup', [
            'name' => 'Jane Starter',
            'email' => 'starter@example.com',
            'password' => 'Password123!',
            'business_name' => 'Unconfigured Plan Biz',
            'business_type' => 'restaurant',
            'address' => 'Plot 12, Main Saddar, Hyderabad',
            'phone' => '+923120000002',
        ]);

        $response->assertStatus(201);

        $business = Business::where('name', 'Unconfigured Plan Biz')->first();
        $this->assertNotNull($business);
        $this->assertNull($business->plan);
        $this->assertFalse($business->hasFeature('ai_bot'));
        $this->assertFalse($business->isAiEnabled());
    }

    /**
     * Requirement C: AI effective state behaves strictly according to plan entitlement and requested toggle.
     */
    public function test_ai_effective_state_requires_both_plan_entitlement_and_active_flag(): void
    {
        // Case 1: ai_active=true, ai_enabled=true, plan=null -> isAiEnabled() must be false
        $businessWithoutPlan = Business::create([
            'name' => 'No Plan Biz',
            'slug' => 'no-plan-biz',
            'type' => 'restaurant',
            'plan' => null,
            'ai_enabled' => true,
            'metadata' => [
                'ai_active' => true,
            ],
        ]);

        $this->assertFalse($businessWithoutPlan->hasFeature('ai_bot'));
        $this->assertFalse($businessWithoutPlan->isAiEnabled());

        // Case 2: valid entitled plan + ai_active=true -> isAiEnabled() must be true
        $businessWithProPlan = Business::create([
            'name' => 'Pro Biz',
            'slug' => 'pro-biz',
            'type' => 'restaurant',
            'plan' => 'Pro',
            'ai_enabled' => true,
            'metadata' => [
                'ai_active' => true,
            ],
        ]);

        $this->assertTrue($businessWithProPlan->hasFeature('ai_bot'));
        $this->assertTrue($businessWithProPlan->isAiEnabled());

        // Case 3: valid entitled plan + ai_active=false -> isAiEnabled() must be false
        $businessWithProDisabled = Business::create([
            'name' => 'Pro Disabled Biz',
            'slug' => 'pro-disabled-biz',
            'type' => 'restaurant',
            'plan' => 'Pro',
            'ai_enabled' => false,
            'metadata' => [
                'ai_active' => false,
            ],
        ]);

        $this->assertTrue($businessWithProDisabled->hasFeature('ai_bot'));
        $this->assertFalse($businessWithProDisabled->isAiEnabled());
    }

    /**
     * Requirement D & E: Canonical operating hours in business_hours, settings save updates business_hours, and
     * legacy metadata cannot override. Sign-up no longer asks for hours (owner decision, 2026-11-03): the account
     * starts with an openly flagged starting week (12:00 PM to 12:00 AM) so it can take orders, and the owner is
     * told to set the real hours in Settings. There are no hidden 09:00-22:00 rows.
     */
    public function test_signup_without_hours_starts_with_the_flagged_default_week(): void
    {
        $response = $this->postJson('/api/v1/auth/signup', [
            'name' => 'No Hours Biz',
            'email' => 'nohours@example.com',
            'password' => 'Password123!',
            'business_name' => 'Empty Hours Bistro',
            'business_type' => 'restaurant',
            'address' => 'Plot 15, Qasimabad, Hyderabad',
            'phone' => '+923120000003',
        ]);

        $response->assertStatus(201);

        $business = Business::where('name', 'Empty Hours Bistro')->first();
        $this->assertNotNull($business);

        $rows = BusinessHour::where('business_id', $business->id)->get();
        $this->assertCount(7, $rows);
        $this->assertTrue($rows->every(fn ($row) => $row->open_time === '12:00:00' && $row->close_time === '00:00:00' && ! $row->is_closed), 'the starting week is 12:00 PM to 12:00 AM, not the old 09:00-22:00');
        $this->assertTrue($business->metadata['hours_are_default'], 'and it is marked as a default so Settings can tell the owner');

        $summary = app(BusinessOperatingHoursService::class)->resolve($business);
        $this->assertSame('business_hours', $summary['source']);
    }

    public function test_settings_save_updates_business_hours_and_metadata_cannot_override(): void
    {
        $user = User::factory()->create();
        $business = Business::create([
            'name' => 'Overnight Diner',
            'slug' => 'overnight-diner',
            'type' => 'restaurant',
            'metadata' => [
                'opening_time' => '08:00', // legacy rogue metadata
                'closing_time' => '17:00',
            ],
        ]);

        BusinessMember::create([
            'business_id' => $business->id,
            'user_id' => $user->id,
            'role' => 'owner',
        ]);

        $token = $user->createToken('test')->plainTextToken;

        // Save canonical hours: 0..6 days with 12:00 -> 00:00
        $hoursPayload = [];
        for ($day = 0; $day < 7; $day++) {
            $hoursPayload[] = [
                'day_of_week' => $day,
                'open_time' => '12:00',
                'close_time' => '00:00',
                'is_closed' => false,
            ];
        }

        $response = $this->withHeader('Authorization', "Bearer {$token}")
            ->withHeader('X-Business-Id', $business->id)
            ->patchJson('/api/v1/workspace', [
                'hours' => $hoursPayload,
            ]);

        $response->assertStatus(200);

        // Fetch workspace again via GET
        $getResponse = $this->withHeader('Authorization', "Bearer {$token}")
            ->withHeader('X-Business-Id', $business->id)
            ->getJson('/api/v1/workspace');

        $getResponse->assertStatus(200);

        // Canonical opening_time and closing_time in GET /workspace must reflect business_hours (12:00 & 00:00)
        // NOT the legacy metadata (08:00 & 17:00)
        $this->assertSame('12:00 PM', $getResponse->json('data.opening_time'));
        $this->assertSame('12:00 AM', $getResponse->json('data.closing_time'));

        // Verify rows in business_hours
        $savedRows = BusinessHour::where('business_id', $business->id)->get();
        $this->assertCount(7, $savedRows);
        foreach ($savedRows as $row) {
            $this->assertSame('12:00:00', $row->open_time);
            $this->assertSame('00:00:00', $row->close_time);
        }
    }

    /**
     * Requirement F: Gateway secret authentication contract.
     */
    public function test_gateway_secret_matching_accepted_mismatch_rejected_missing_fails_closed(): void
    {
        $secret = 'test_secret_convergence_98765';
        config(['services.whatsapp_gateway.secret' => $secret]);

        $business = Business::create([
            'name' => 'Gateway Biz',
            'slug' => 'gateway-biz',
            'type' => 'restaurant',
        ]);

        $payload = [
            'event_id' => 'evt_test_sec_1',
            'event_type' => 'connection.connected',
            'session_id' => $business->id,
            'occurred_at' => now()->toISOString(),
            'payload' => [
                'status' => 'connected',
            ],
        ];

        // 1. Missing secret header fails closed (401)
        $missingResponse = $this->postJson('/api/internal/v1/whatsapp/events', $payload);
        $missingResponse->assertStatus(401);

        // 2. Mismatched secret header is rejected (401)
        $mismatchResponse = $this->withHeader('X-Gateway-Secret', 'wrong_secret_value')
            ->postJson('/api/internal/v1/whatsapp/events', $payload);
        $mismatchResponse->assertStatus(401);

        // 3. Matching secret header is accepted (200)
        $matchingResponse = $this->withHeader('X-Gateway-Secret', $secret)
            ->postJson('/api/internal/v1/whatsapp/events', $payload);
        $matchingResponse->assertStatus(200);
    }
}
