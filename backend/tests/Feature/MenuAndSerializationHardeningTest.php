<?php

namespace Tests\Feature;

use App\Domain\AI\Contracts\ChatbotEngine;
use App\Domain\Restaurant\Services\CatalogSearchService;
use App\Domain\Restaurant\Services\MenuFlyerService;
use App\Events\ConversationUpdated;
use App\Events\MessageCreated;
use App\Jobs\ProcessConversationMessage;
use App\Models\Business;
use App\Models\BusinessAiBillingSetting;
use App\Models\BusinessAiBudgetEntry;
use App\Models\Conversation;
use App\Models\Customer;
use App\Models\FxRateSnapshot;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\MenuItemVariant;
use App\Models\Message;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class MenuAndSerializationHardeningTest extends TestCase
{
    use RefreshDatabase;

    protected Business $business;

    protected Customer $customer;

    protected Conversation $conversation;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bindDeterministicGeminiRuntimeForNonProviderTest();

        Event::fake([
            MessageCreated::class,
            ConversationUpdated::class,
        ]);

        Artisan::call('ai:sync-pricing-catalog');

        FxRateSnapshot::create([
            'base_currency' => 'USD',
            'quote_currency' => 'PKR',
            'rate' => '278.50',
            'effective_from' => now()->subDay(),
            'source' => 'bootstrap',
            'captured_at' => now(),
        ]);

        $this->business = Business::create([
            'name' => 'Zero Fabrication Cafe',
            'slug' => 'zero-fab-'.uniqid(),
            'type' => 'restaurant',
            'plan' => 'Pro',
            'is_active' => true,
            'capabilities' => ['inbox', 'menu', 'orders', 'customers', 'knowledge', 'analytics', 'whatsapp_gateway'],
            'metadata' => [
                'ai_active' => true,
            ],
        ]);

        BusinessAiBillingSetting::create([
            'business_id' => $this->business->id,
            'billing_type' => 'prepaid',
            'hard_stop_enabled' => false,
            'managed_fee_mode' => 'global',
        ]);

        BusinessAiBudgetEntry::create([
            'business_id' => $this->business->id,
            'entry_type' => 'top_up',
            'amount_minor' => 10000000,
            'currency' => 'PKR',
            'reference' => 'topup_'.uniqid(),
        ]);

        $this->customer = Customer::create([
            'business_id' => $this->business->id,
            'name' => 'Alice Customer',
            'phone' => '+923009998877',
        ]);

        $this->conversation = Conversation::create([
            'business_id' => $this->business->id,
            'customer_id' => $this->customer->id,
            'channel' => 'whatsapp',
            'status' => 'open',
            'handling_mode' => 'ai',
        ]);

        Http::fake([
            'https://generativelanguage.googleapis.com/*' => Http::response([
                'candidates' => [
                    [
                        'content' => [
                            'parts' => [
                                [
                                    'functionCall' => [
                                        'name' => 'Browse_Catalog',
                                        'args' => (object) [],
                                    ],
                                ],
                            ],
                        ],
                        'finishReason' => 'STOP',
                    ],
                ],
                'usageMetadata' => [
                    'promptTokenCount' => 10,
                    'candidatesTokenCount' => 5,
                    'totalTokenCount' => 15,
                ],
            ], 200),
        ]);
    }

    /**
     * Test A: no flyer + 0 items + 0 deals
     * => catalog_status is empty
     * => text_menu is null
     * => exactly one truthful "menu unavailable" response
     * => no flyer media
     * => no "yeh raha menu"
     */
    public function test_a_empty_catalog_returns_truthful_unavailable_response()
    {
        $catalogService = app(CatalogSearchService::class);
        $browse = $catalogService->browse($this->business->id);

        $this->assertEquals('empty', $browse['catalog_status']);
        $this->assertFalse($browse['has_flyer_images']);
        $this->assertEquals(0, $browse['total_items']);
        $this->assertEquals(0, $browse['total_deals']);
        $this->assertNull($browse['text_menu']);
        $this->assertStringContainsString('empty', $browse['instruction']);

        $msg = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => 'menu dikhao',
        ]);

        $engine = app(ChatbotEngine::class);
        $res = $engine->respond($this->conversation, $msg);

        $this->assertTrue($res['success']);
        $this->assertStringContainsString('Maazrat', $res['reply']);
        $this->assertStringNotContainsString('Yeh raha hamara menu', $res['reply']);
        $this->assertStringNotContainsString('yeh raha menu', strtolower($res['reply']));
    }

    /**
     * Test B: no flyer + real available items
     * => actual DB text menu
     */
    public function test_b_no_flyer_with_real_items_returns_canonical_text_menu()
    {
        $cat = MenuCategory::create([
            'business_id' => $this->business->id,
            'name' => 'Starters',
            'sort_order' => 1,
            'is_active' => true,
        ]);

        MenuItem::create([
            'business_id' => $this->business->id,
            'category_id' => $cat->id,
            'name' => 'Garlic Bread',
            'description' => 'Crispy garlic bread with cheese',
            'price' => 350.00,
            'is_available' => true,
        ]);

        $catalogService = app(CatalogSearchService::class);
        $browse = $catalogService->browse($this->business->id);

        $this->assertEquals('available', $browse['catalog_status']);
        $this->assertFalse($browse['has_flyer_images']);
        $this->assertEquals(1, $browse['total_items']);
        $this->assertNotNull($browse['text_menu']);
        $this->assertStringContainsString('Garlic Bread', $browse['text_menu']);
        $this->assertStringContainsString('PKR 350', $browse['text_menu']);

        $msg = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => 'menu dikhao',
        ]);

        $engine = app(ChatbotEngine::class);
        $res = $engine->respond($this->conversation, $msg);

        $this->assertTrue($res['success']);
        $this->assertStringContainsString('Garlic Bread', $res['reply']);
        $this->assertStringContainsString('PKR 350', $res['reply']);
    }

    /**
     * Test C: flyer exists
     * => actual flyer media is sent
     */
    public function test_c_flyer_exists_returns_short_greeting_and_attaches_media()
    {
        Storage::fake('public');
        $flyerService = app(MenuFlyerService::class);
        $file = UploadedFile::fake()->create('menu_flyer.jpg', 500, 'image/jpeg');
        $flyerService->storeFlyer($file, $this->business->id, 'public');

        $catalogService = app(CatalogSearchService::class);
        $browse = $catalogService->browse($this->business->id);

        $this->assertEquals('available', $browse['catalog_status']);
        $this->assertTrue($browse['has_flyer_images']);
        $this->assertCount(1, $browse['flyer_images']);

        $msg = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => 'menu share krdo',
        ]);

        $engine = app(ChatbotEngine::class);
        $res = $engine->respond($this->conversation, $msg);

        $this->assertTrue($res['success']);
        $this->assertEquals('Yeh raha hamara menu! 📜', $res['reply']);
        $this->assertContains('Browse_Catalog', $res['used_tools']);
    }

    /**
     * Test D: empty catalog must never fabricate products/deals
     */
    public function test_d_empty_catalog_never_fabricates_products_or_deals()
    {
        $msg = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => 'what deals do you have?',
        ]);

        $engine = app(ChatbotEngine::class);
        $res = $engine->respond($this->conversation, $msg);

        $this->assertTrue($res['success']);
        $this->assertStringContainsString('Maazrat', $res['reply']);
        $this->assertStringNotContainsString('Deal 1', $res['reply']);
        $this->assertStringNotContainsString('Zinger', $res['reply']);
        $this->assertStringNotContainsString('Pizza', $res['reply']);
    }

    /**
     * Test E: delayed previous conversational turn + newer inbound message
     * => stale non-mutating reply cannot arrive after/compete with current request
     */
    public function test_e_stale_non_mutating_turn_is_suppressed()
    {
        // Message 1 (earlier)
        $msg1 = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => 'cart dikha',
            'created_at' => now()->subSeconds(5),
        ]);

        // Message 2 (newer)
        $msg2 = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => 'nevermind',
            'created_at' => now(),
        ]);

        // Execute ProcessConversationMessage job for Message 1 (obsolete turn)
        $job = new ProcessConversationMessage($this->conversation->id, $msg1->id);
        $engine = app(ChatbotEngine::class);
        $job->handle($engine);

        // Assert no outbound reply was dispatched for Message 1
        $outboundCount = Message::where('conversation_id', $this->conversation->id)
            ->where('direction', 'outbound')
            ->count();

        $this->assertEquals(0, $outboundCount);
    }

    /**
     * Test F: preserve existing per-conversation serialization and mutation safety
     */
    public function test_f_mutating_turn_is_preserved_even_with_newer_inbound_message()
    {
        $this->conversation->update(['metadata' => ['is_test' => true]]);
        $cat = MenuCategory::create([
            'business_id' => $this->business->id,
            'name' => 'Burgers',
            'sort_order' => 1,
            'is_active' => true,
        ]);

        $item = MenuItem::create([
            'business_id' => $this->business->id,
            'category_id' => $cat->id,
            'name' => 'Zinger Deluxe',
            'price' => 500.00,
            'is_available' => true,
        ]);

        // Variant items
        MenuItemVariant::create([
            'business_id' => $this->business->id,
            'item_id' => $item->id,
            'name' => 'Regular',
            'price_override' => 500.00,
            'is_available' => true,
        ]);

        MenuItemVariant::create([
            'business_id' => $this->business->id,
            'item_id' => $item->id,
            'name' => 'Large',
            'price_override' => 700.00,
            'is_available' => true,
        ]);

        // Pending variant selection clarification (mutation path)
        $meta = $this->conversation->metadata ?? [];
        $meta['pending_clarification'] = [
            'type' => 'variant_selection',
            'menu_item_id' => (string) $item->id,
            'quantity' => 1,
            'created_at' => now()->toIso8601String(),
        ];
        $this->conversation->update(['metadata' => $meta]);

        // Message 1 (mutation turn: selecting variant)
        $msg1 = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => 'regular',
            'created_at' => now()->subSeconds(5),
        ]);

        // Message 2 (newer inbound message)
        $msg2 = Message::create([
            'business_id' => $this->business->id,
            'conversation_id' => $this->conversation->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => 'total kitna hua?',
            'created_at' => now(),
        ]);

        // Process Message 1 (mutating turn)
        $job = new ProcessConversationMessage($this->conversation->id, $msg1->id);
        $engine = app(ChatbotEngine::class);
        $job->handle($engine);

        // Assert mutation reply WAS created and preserved for Message 1
        $outboundMsg = Message::where('conversation_id', $this->conversation->id)
            ->where('direction', 'outbound')
            ->first();

        $this->assertNotNull($outboundMsg);
        $this->assertStringContainsString('Zinger Deluxe', $outboundMsg->content);
        $cart = \App\Models\Cart::where('conversation_id', $this->conversation->id)
            ->where('status', 'active')->with('items')->firstOrFail();
        $this->assertSame(1, $cart->items->count());
        $this->assertSame(1, (int) $cart->items->first()->quantity);
    }
}
