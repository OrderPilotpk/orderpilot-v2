<?php

namespace Tests\Feature;

use App\Domain\AI\Profiles\AiProfileResolver;
use App\Domain\AI\Runtime\AgentRuntime;
use App\Domain\AI\Services\NativeChatbotEngine;
use App\Domain\AI\Tools\BusinessInfoTool;
use App\Enums\BusinessType;
use App\Models\Business;
use App\Models\BusinessHour;
use App\Services\BusinessOperatingHoursService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BusinessOperatingHoursCanonicalTest extends TestCase
{
    use RefreshDatabase;

    private BusinessOperatingHoursService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->service = new BusinessOperatingHoursService();
    }

    public function test_business_hours_wins_over_metadata(): void
    {
        $business = Business::create([
            'name' => 'Burger House',
            'slug' => 'burger-house-1',
            'type' => 'restaurant',
            'phone' => '+923001234567',
            'currency' => 'PKR',
            'timezone' => 'Asia/Karachi',
            'metadata' => [
                'opening_time' => '10:00 AM',
                'closing_time' => '10:00 PM',
            ],
        ]);

        // Monday (1) business_hours: 09:00 to 22:00
        BusinessHour::create([
            'business_id' => $business->id,
            'day_of_week' => 1,
            'open_time' => '09:00:00',
            'close_time' => '22:00:00',
            'is_closed' => false,
        ]);

        // Test at 09:30 AM on a Monday in Asia/Karachi (2026-09-14 is Monday)
        $mockMonday930 = Carbon::parse('2026-09-14 09:30:00', 'Asia/Karachi');

        $result = $this->service->resolve($business, $mockMonday930);

        $this->assertTrue($result['is_open']);
        $this->assertEquals('OPEN', $result['status']);
        $this->assertEquals('business_hours', $result['source']);
        $this->assertEquals('9:00 AM', $result['today_open_time']);
        $this->assertEquals('10:00 PM', $result['today_close_time']);
        $this->assertFalse($result['is_closed_today']);
    }

    public function test_closed_day_resolves_to_not_open(): void
    {
        $business = Business::create([
            'name' => 'Burger House',
            'slug' => 'burger-house-2',
            'type' => 'restaurant',
            'phone' => '+923001234567',
            'currency' => 'PKR',
            'timezone' => 'Asia/Karachi',
        ]);

        // Sunday (0) closed
        BusinessHour::create([
            'business_id' => $business->id,
            'day_of_week' => 0,
            'open_time' => '09:00:00',
            'close_time' => '22:00:00',
            'is_closed' => true,
        ]);

        $mockSunday = Carbon::parse('2026-09-13 14:00:00', 'Asia/Karachi'); // 2026-09-13 is Sunday

        $result = $this->service->resolve($business, $mockSunday);

        $this->assertFalse($result['is_open']);
        $this->assertEquals('CLOSED', $result['status']);
        $this->assertTrue($result['is_closed_today']);
        $this->assertEquals('business_hours', $result['source']);
    }

    public function test_metadata_fallback_when_no_usable_business_hours_exist(): void
    {
        $business = Business::create([
            'name' => 'Burger House',
            'slug' => 'burger-house-3',
            'type' => 'restaurant',
            'phone' => '+923001234567',
            'currency' => 'PKR',
            'timezone' => 'Asia/Karachi',
            'metadata' => [
                'opening_time' => '10:00 AM',
                'closing_time' => '10:00 PM',
            ],
        ]);

        // No business_hours rows exist in DB

        $mockTimeInside = Carbon::parse('2026-09-14 15:00:00', 'Asia/Karachi');
        $resultInside = $this->service->resolve($business, $mockTimeInside);

        $this->assertTrue($resultInside['is_open']);
        $this->assertEquals('metadata_fallback', $resultInside['source']);
        $this->assertEquals('10:00 AM', $resultInside['today_open_time']);
        $this->assertEquals('10:00 PM', $resultInside['today_close_time']);

        $mockTimeOutside = Carbon::parse('2026-09-14 08:00:00', 'Asia/Karachi');
        $resultOutside = $this->service->resolve($business, $mockTimeOutside);

        $this->assertFalse($resultOutside['is_open']);
        $this->assertEquals('metadata_fallback', $resultOutside['source']);
    }

    public function test_overnight_schedule_resolves_open(): void
    {
        $business = Business::create([
            'name' => 'Burger House',
            'slug' => 'burger-house-4',
            'type' => 'restaurant',
            'phone' => '+923001234567',
            'currency' => 'PKR',
            'timezone' => 'Asia/Karachi',
        ]);

        // Monday (1) overnight: 18:00 to 02:00
        BusinessHour::create([
            'business_id' => $business->id,
            'day_of_week' => 1,
            'open_time' => '18:00:00',
            'close_time' => '02:00:00',
            'is_closed' => false,
        ]);

        // At 01:00 AM on Tuesday early morning (in Monday's overnight range)
        $mockTime = Carbon::parse('2026-09-15 01:00:00', 'Asia/Karachi');

        $result = $this->service->resolve($business, $mockTime);

        $this->assertTrue($result['is_open']);
        $this->assertEquals('OPEN', $result['status']);
        $this->assertEquals('business_hours', $result['source']);
    }

    public function test_native_chatbot_engine_and_business_info_tool_alignment(): void
    {
        $business = Business::create([
            'name' => 'Burger House',
            'slug' => 'burger-house-5',
            'type' => 'restaurant',
            'phone' => '+923001234567',
            'currency' => 'PKR',
            'timezone' => 'Asia/Karachi',
            'metadata' => [
                'opening_time' => '10:00 AM',
                'closing_time' => '10:00 PM',
                'delivery_fee' => 120.00,
            ],
        ]);

        BusinessHour::create([
            'business_id' => $business->id,
            'day_of_week' => 1,
            'open_time' => '09:00:00',
            'close_time' => '23:00:00',
            'is_closed' => false,
        ]);

        $tool = new BusinessInfoTool(app(\App\Services\BusinessProfileService::class), $this->service);
        $toolResult = $tool->execute([], ['business_id' => $business->id]);

        $this->assertArrayHasKey('is_open', $toolResult);
        $this->assertArrayHasKey('operating_status', $toolResult);
        $this->assertArrayHasKey('operating_hours', $toolResult);
        $this->assertEquals('business_hours', $toolResult['operating_hours_source']);

        $serviceResolution = $this->service->resolve($business);
        $this->assertEquals($serviceResolution['is_open'], $toolResult['is_open']);
        $this->assertEquals($serviceResolution['status_text'], $toolResult['operating_status']);
    }

    public function test_native_chatbot_engine_runtime_respond_uses_canonical_operating_hours(): void
    {
        $business = Business::create([
            'name' => 'Burger House',
            'slug' => 'burger-house-runtime-1',
            'type' => 'restaurant',
            'phone' => '+923001234567',
            'currency' => 'PKR',
            'timezone' => 'Asia/Karachi',
        ]);

        $todayDay = (int) Carbon::now('Asia/Karachi')->format('w');
        BusinessHour::create([
            'business_id' => $business->id,
            'day_of_week' => $todayDay,
            'open_time' => '09:00:00',
            'close_time' => '22:00:00',
            'is_closed' => false,
        ]);

        $customer = \App\Models\Customer::create([
            'business_id' => $business->id,
            'name' => 'Bilal',
            'phone' => '+923001122334',
        ]);

        $conversation = \App\Models\Conversation::create([
            'business_id' => $business->id,
            'customer_id' => $customer->id,
            'status' => 'active',
            'ai_status' => 'bot_active',
        ]);

        $incomingMsg = \App\Models\Message::create([
            'business_id' => $business->id,
            'conversation_id' => $conversation->id,
            'client_message_id' => 'msg_runtime_001',
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => 'Hello timings kya hain?',
            'status' => 'received',
        ]);

        $mockRuntime = $this->createMock(AgentRuntime::class);
        $capturedSystemPrompt = null;
        $mockRuntime->expects($this->once())
            ->method('run')
            ->willReturnCallback(function ($systemInstruction, $messages, $content, $context, $tools) use (&$capturedSystemPrompt) {
                $capturedSystemPrompt = $systemInstruction;
                return [
                    'success' => true,
                    'reply' => 'Hamari timings 9:00 AM se 10:00 PM tak hain.',
                    'handoff_required' => false,
                    'intent' => 'general_query',
                    'confidence' => 0.98,
                    'used_tools' => [],
                    'tool_traces' => [],
                ];
            });

        $engine = new NativeChatbotEngine(
            $mockRuntime,
            app(AiProfileResolver::class),
            $this->service
        );

        $result = $engine->respond($conversation, $incomingMsg);

        $this->assertTrue($result['success']);
        $this->assertNotNull($capturedSystemPrompt);
        $this->assertStringContainsString('Current Local Time:', $capturedSystemPrompt);
        $this->assertStringContainsString('Opening Time: 9:00 AM', $capturedSystemPrompt);
        $this->assertStringContainsString('Closing Time: 10:00 PM', $capturedSystemPrompt);
    }

    public function test_native_chatbot_engine_runtime_respond_handles_closed_day_safely(): void
    {
        $business = Business::create([
            'name' => 'Burger House',
            'slug' => 'burger-house-runtime-closed',
            'type' => 'restaurant',
            'phone' => '+923001234567',
            'currency' => 'PKR',
            'timezone' => 'Asia/Karachi',
        ]);

        $todayDay = (int) Carbon::now('Asia/Karachi')->format('w');
        BusinessHour::create([
            'business_id' => $business->id,
            'day_of_week' => $todayDay,
            'open_time' => '09:00:00',
            'close_time' => '22:00:00',
            'is_closed' => true,
        ]);

        $customer = \App\Models\Customer::create([
            'business_id' => $business->id,
            'name' => 'Tariq',
            'phone' => '+923001122335',
        ]);

        $conversation = \App\Models\Conversation::create([
            'business_id' => $business->id,
            'customer_id' => $customer->id,
            'status' => 'active',
            'ai_status' => 'bot_active',
        ]);

        $incomingMsg = \App\Models\Message::create([
            'business_id' => $business->id,
            'conversation_id' => $conversation->id,
            'client_message_id' => 'msg_runtime_002',
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => 'Store open hai?',
            'status' => 'received',
        ]);

        $mockRuntime = $this->createMock(AgentRuntime::class);
        $capturedSystemPrompt = null;
        $mockRuntime->expects($this->once())
            ->method('run')
            ->willReturnCallback(function ($systemInstruction, $messages, $content, $context, $tools) use (&$capturedSystemPrompt) {
                $capturedSystemPrompt = $systemInstruction;
                return [
                    'success' => true,
                    'reply' => 'Maazrat, aaj restaurant closed hai.',
                    'handoff_required' => false,
                    'intent' => 'general_query',
                    'confidence' => 0.98,
                    'used_tools' => [],
                    'tool_traces' => [],
                ];
            });

        $engine = new NativeChatbotEngine(
            $mockRuntime,
            app(AiProfileResolver::class),
            $this->service
        );

        $result = $engine->respond($conversation, $incomingMsg);

        $this->assertTrue($result['success']);
        $this->assertNotNull($capturedSystemPrompt);
        $this->assertStringContainsString('Operating Status Right Now: CLOSED', $capturedSystemPrompt);
        $this->assertStringContainsString('Closed Today', $capturedSystemPrompt);
    }
}
