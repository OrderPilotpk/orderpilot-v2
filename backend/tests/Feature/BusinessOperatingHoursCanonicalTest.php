<?php

namespace Tests\Feature;

use App\Domain\AI\Profiles\AiProfileResolver;
use App\Domain\AI\Runtime\AgentRuntime;
use App\Domain\AI\Services\ConversationSessionManager;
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

    /**
     * Test saving opening 09:00 and next-day closing 03:00 via WorkspaceService,
     * verifying database persistence, workspace reload representation,
     * and overnight open/closed calculation at 11:00 PM and 2:00 AM.
     */
    public function test_profile_opening_closing_time_save_and_overnight_open_closed_calculation(): void
    {
        $user = \App\Models\User::create([
            'name' => 'Owner',
            'email' => 'owner_'.\Illuminate\Support\Str::random(6).'@orderpilot.test',
            'password' => bcrypt('secret123'),
        ]);

        $business = Business::create([
            'name' => 'Late Night Diner',
            'slug' => 'late-night-diner-'.\Illuminate\Support\Str::random(6),
            'type' => 'restaurant',
            'phone' => '+923001234567',
            'currency' => 'PKR',
            'timezone' => 'Asia/Karachi',
        ]);

        \App\Models\BusinessMember::create([
            'business_id' => $business->id,
            'user_id' => $user->id,
            'role' => 'owner',
            'is_active' => true,
        ]);
        \App\Domain\MultiTenancy\CurrentBusinessResolver::set($business);

        $workspaceService = app(\App\Services\WorkspaceService::class);

        // 1. Save opening time 09:00 and next-day closing 03:00
        $updatedBiz = $workspaceService->updateWorkspace($business, [
            'opening_time' => '09:00',
            'closing_time' => '03:00',
        ]);

        // 2. Assert persisted values in database (BusinessHour for days 0-6)
        $hours = $updatedBiz->hours()->orderBy('day_of_week')->get();
        $this->assertCount(7, $hours);
        foreach ($hours as $h) {
            $this->assertEquals('09:00:00', $h->open_time);
            $this->assertEquals('03:00:00', $h->close_time);
            $this->assertFalse((bool) $h->is_closed);
        }

        // 3. Assert getCurrentWorkspace representation returns 9:00 AM and 3:00 AM
        $workspaceData = $workspaceService->getCurrentWorkspace($user);
        $this->assertEquals('9:00 AM', $workspaceData['opening_time']);
        $this->assertEquals('3:00 AM', $workspaceData['closing_time']);

        // 4. Assert restaurant open/closed calculation:
        // Case A: 11:00 PM (23:00) -> OPEN
        $at11pm = Carbon::parse('2026-10-15 23:00:00', 'Asia/Karachi');
        $statusAt11pm = $this->service->resolve($updatedBiz, $at11pm);
        $this->assertTrue($statusAt11pm['is_open'], 'Restaurant must be OPEN at 11:00 PM');
        $this->assertEquals('OPEN', $statusAt11pm['status']);

        // Overnight carryover from Thursday applies on Friday until (but not including) 03:00.
        foreach ([
            '2026-10-16 01:27:00' => true,
            '2026-10-16 02:59:00' => true,
            '2026-10-16 03:00:00' => false,
            '2026-10-16 08:59:00' => false,
        ] as $time => $expectedOpen) {
            $status = $this->service->resolve($updatedBiz, Carbon::parse($time, 'Asia/Karachi'));
            $this->assertSame($expectedOpen, $status['is_open'], "Unexpected status at {$time} Asia/Karachi");
        }

        $customer = \App\Models\Customer::create([
            'business_id' => $updatedBiz->id,
            'name' => 'Late-night customer',
            'phone' => '+923001112233',
        ]);
        $conversation = \App\Models\Conversation::create([
            'business_id' => $updatedBiz->id,
            'customer_id' => $customer->id,
            'status' => 'active',
            'ai_status' => 'bot_active',
        ]);
        $clearMessage = \App\Models\Message::create([
            'business_id' => $updatedBiz->id,
            'conversation_id' => $conversation->id,
            'client_message_id' => 'msg_clear_status_invariant',
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => 'Clear',
            'status' => 'received',
        ]);

        $at127 = Carbon::parse('2026-10-16 01:27:00', 'Asia/Karachi');
        $beforeClear = $this->service->resolve($updatedBiz, $at127);
        app(ConversationSessionManager::class)->handleResetCommand($conversation, $clearMessage);
        $afterClear = $this->service->resolve($updatedBiz, $at127);
        $this->assertSame($beforeClear['is_open'], $afterClear['is_open']);
    }

    public function test_ai_context_and_proposals_use_an_absolute_sixty_minute_window_without_mutating_cart_or_history(): void
    {
        $business = Business::create([
            'name' => 'Context Cafe', 'slug' => 'context-cafe', 'type' => 'restaurant',
            'phone' => '+923001234568', 'currency' => 'PKR', 'timezone' => 'Asia/Karachi',
        ]);
        $customer = \App\Models\Customer::create(['business_id' => $business->id, 'name' => 'Ali', 'phone' => '+923001122336']);
        $conversation = \App\Models\Conversation::create(['business_id' => $business->id, 'customer_id' => $customer->id, 'status' => 'active', 'ai_status' => 'bot_active', 'metadata' => ['ai_session_started_at' => now()->subMinutes(59)->toIso8601String()]]);
        $recent = \App\Models\Message::create(['business_id' => $business->id, 'conversation_id' => $conversation->id, 'client_message_id' => 'context-59', 'direction' => 'inbound', 'sender_type' => 'customer', 'content' => 'include at 59', 'status' => 'received', 'created_at' => now()->subMinutes(59), 'updated_at' => now()->subMinutes(59)]);
        $old = \App\Models\Message::create(['business_id' => $business->id, 'conversation_id' => $conversation->id, 'client_message_id' => 'context-61', 'direction' => 'inbound', 'sender_type' => 'customer', 'content' => '2 Context Burger', 'status' => 'received', 'created_at' => now()->subMinutes(61), 'updated_at' => now()->subMinutes(61)]);
        $incoming = \App\Models\Message::create(['business_id' => $business->id, 'conversation_id' => $conversation->id, 'client_message_id' => 'context-now', 'direction' => 'inbound', 'sender_type' => 'customer', 'content' => 'menu?', 'status' => 'received']);
        $cart = \App\Models\Cart::create(['business_id' => $business->id, 'conversation_id' => $conversation->id, 'customer_id' => $customer->id, 'cart_type' => 'restaurant', 'status' => 'active', 'subtotal' => 0, 'delivery_fee' => 0, 'discount' => 0, 'total' => 0, 'version' => 1]);
        $capturedHistory = [];
        $runtime = $this->createMock(AgentRuntime::class);
        $runtime->method('run')->willReturnCallback(function ($instruction, $messages) use (&$capturedHistory) {
            $capturedHistory = $messages;
            return ['success' => true, 'reply' => 'Menu available hai.', 'handoff_required' => false, 'intent' => 'general_query', 'confidence' => 1, 'used_tools' => [], 'tool_traces' => []];
        });
        (new NativeChatbotEngine($runtime, app(AiProfileResolver::class), $this->service))->respond($conversation, $incoming);
        $historyText = collect($capturedHistory)->pluck('text')->all();
        $this->assertContains('include at 59', $historyText);
        $this->assertNotContains('2 Context Burger', $historyText);
        $this->assertDatabaseHas('messages', ['id' => $old->id]);
        $this->assertSame('active', $cart->fresh()->status);

        $category = \App\Models\MenuCategory::create(['business_id' => $business->id, 'name' => 'Burgers']);
        $item = \App\Models\MenuItem::create(['business_id' => $business->id, 'category_id' => $category->id, 'name' => 'Context Burger', 'price' => 500, 'is_available' => true]);
        $proposal = app(\App\Domain\AI\Tools\ProposeItemTool::class)->execute(['item_id' => (string) $item->id], ['business_id' => $business->id, 'conversation_id' => $conversation->id, 'incoming_text' => 'price kya hai?']);
        $this->assertFalse($proposal['success']);
        $this->assertSame('CUSTOMER_INTENT_UNGROUNDED', $proposal['error']);
    }
}
