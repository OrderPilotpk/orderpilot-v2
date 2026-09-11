<?php

namespace Tests\Feature;

use App\Domain\AI\Services\AiToolTokenService;
use App\Models\Business;
use App\Models\BusinessHour;
use App\Models\Conversation;
use App\Models\Customer;
use App\Models\KnowledgeChunk;
use App\Models\KnowledgeFaq;
use App\Models\KnowledgeSource;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\MenuItemAddOn;
use App\Models\MenuItemVariant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AiToolTokenAndEndpointsTest extends TestCase
{
    use RefreshDatabase;

    private Business $businessA;
    private Business $businessB;
    private Conversation $conversationA;
    private AiToolTokenService $tokenService;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tokenService = new AiToolTokenService();

        // Business A: Restaurant
        $this->businessA = Business::create([
            'name' => 'Kababish Grill',
            'slug' => 'kababish-grill',
            'type' => 'restaurant',
            'phone' => '+923001112223',
            'metadata' => [
                'delivery_fee' => 150,
                'min_order_amount' => 500,
                'address' => 'AutoBhan Road, Hyderabad',
            ],
        ]);

        // Operating hours for Business A (Monday = 1)
        BusinessHour::create([
            'business_id' => $this->businessA->id,
            'day_of_week' => 1,
            'open_time' => '12:00',
            'close_time' => '23:30',
            'is_closed' => false,
        ]);

        // Menu items for Business A
        $category = MenuCategory::create([
            'business_id' => $this->businessA->id,
            'name' => 'Burgers',
            'sort_order' => 1,
        ]);

        $itemA = MenuItem::create([
            'business_id' => $this->businessA->id,
            'category_id' => $category->id,
            'name' => 'Zinger Burger',
            'description' => 'Crispy fried chicken burger',
            'price' => 550.00,
            'is_available' => true,
        ]);

        MenuItemVariant::create([
            'business_id' => $this->businessA->id,
            'item_id' => $itemA->id,
            'name' => 'With Double Cheese',
            'price_override' => 620.00,
        ]);

        MenuItemAddOn::create([
            'business_id' => $this->businessA->id,
            'item_id' => $itemA->id,
            'name' => 'Garlic Mayo Dip',
            'price' => 50.00,
        ]);

        // Knowledge for Business A
        $source = KnowledgeSource::create([
            'business_id' => $this->businessA->id,
            'name' => 'Delivery FAQ',
            'type' => 'faq',
            'status' => 'ready',
        ]);

        KnowledgeFaq::create([
            'business_id' => $this->businessA->id,
            'source_id' => $source->id,
            'question' => 'Qasimabad delivery hoti hai?',
            'answer' => 'Ji bilkul, Qasimabad mein 150 PKR delivery fee ke sath delivery available hai.',
            'is_active' => true,
        ]);

        $customerA = Customer::create([
            'business_id' => $this->businessA->id,
            'name' => 'Customer A',
            'phone' => '+923001234567',
        ]);

        $this->conversationA = Conversation::create([
            'business_id' => $this->businessA->id,
            'customer_id' => $customerA->id,
            'channel' => 'whatsapp',
            'handling_mode' => 'ai',
        ]);

        // Business B: Another Restaurant
        $this->businessB = Business::create([
            'name' => 'Pizza Palace',
            'slug' => 'pizza-palace',
            'type' => 'restaurant',
            'phone' => '+923009998887',
        ]);

        // Category and Menu item for Business B
        $catB = MenuCategory::create([
            'business_id' => $this->businessB->id,
            'name' => 'Pizzas',
            'sort_order' => 1,
        ]);

        MenuItem::create([
            'business_id' => $this->businessB->id,
            'category_id' => $catB->id,
            'name' => 'Zinger Pizza',
            'price' => 1200.00,
            'is_available' => true,
        ]);
    }

    public function test_tool_token_generation_and_verification(): void
    {
        $token = $this->tokenService->generateToken($this->businessA->id, $this->conversationA->id);
        $claims = $this->tokenService->verifyToken($token, 'search_catalog');

        $this->assertEquals($this->businessA->id, $claims['business_id']);
        $this->assertEquals($this->conversationA->id, $claims['conversation_id']);
        $this->assertContains('search_catalog', $claims['allowed_tools']);
    }

    public function test_expired_tool_token_is_rejected(): void
    {
        // Expired 10 seconds ago
        $token = $this->tokenService->generateToken($this->businessA->id, $this->conversationA->id, ['search_catalog'], -10);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Tool token has expired.');
        $this->tokenService->verifyToken($token);
    }

    public function test_tampered_tool_token_signature_is_rejected(): void
    {
        $token = $this->tokenService->generateToken($this->businessA->id, $this->conversationA->id);
        $tamperedToken = $token . 'forged';

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid tool token signature.');
        $this->tokenService->verifyToken($tamperedToken);
    }

    public function test_unauthorized_tool_request_is_rejected(): void
    {
        $token = $this->tokenService->generateToken($this->businessA->id, $this->conversationA->id, ['search_catalog']);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage("Tool 'search_knowledge' is not permitted by this token.");
        $this->tokenService->verifyToken($token, 'search_knowledge');
    }

    public function test_catalog_search_scoped_to_business_and_returns_real_db_prices(): void
    {
        $token = $this->tokenService->generateToken($this->businessA->id, $this->conversationA->id);

        $response = $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson('/api/internal/v1/ai/tools/catalog/search', [
                'query' => 'Zinger',
            ]);

        $response->assertStatus(200)
            ->assertJsonPath('count', 1)
            ->assertJsonPath('items.0.name', 'Zinger Burger')
            ->assertJsonPath('items.0.price', 550)
            ->assertJsonPath('items.0.variants.0.name', 'With Double Cheese')
            ->assertJsonPath('items.0.variants.0.price', 620)
            ->assertJsonPath('items.0.add_ons.0.name', 'Garlic Mayo Dip')
            ->assertJsonPath('items.0.add_ons.0.price', 50);

        // Business B item 'Zinger Pizza' MUST NOT appear
        $items = collect($response->json('items'));
        $this->assertFalse($items->contains('name', 'Zinger Pizza'));
    }

    public function test_business_id_in_request_body_is_ignored_and_token_claims_are_enforced(): void
    {
        $token = $this->tokenService->generateToken($this->businessA->id, $this->conversationA->id);

        // Malicious or mismatched request body attempting to query Business B
        $response = $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson('/api/internal/v1/ai/tools/catalog/search', [
                'business_id' => $this->businessB->id,
                'query' => 'Pizza',
            ]);

        // Returns Business A results only (0 items for 'Pizza' in Business A)
        $response->assertStatus(200)
            ->assertJsonPath('count', 0);
    }

    public function test_business_info_tool_returns_hours_and_delivery_config(): void
    {
        $token = $this->tokenService->generateToken($this->businessA->id, $this->conversationA->id);

        $response = $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson('/api/internal/v1/ai/tools/business/info');

        $response->assertStatus(200)
            ->assertJsonPath('name', 'Kababish Grill')
            ->assertJsonPath('delivery_fee', 150)
            ->assertJsonPath('min_order_amount', 500)
            ->assertJsonPath('operating_hours.0.day', 'monday')
            ->assertJsonPath('operating_hours.0.open', '12:00');
    }

    public function test_knowledge_search_is_strictly_scoped_to_business_no_cross_tenant(): void
    {
        // Business B knowledge FAQ
        $sourceB = KnowledgeSource::create([
            'business_id' => $this->businessB->id,
            'name' => 'Pizza Palace Secret Sauce',
            'type' => 'document',
            'status' => 'ready',
        ]);
        KnowledgeFaq::create([
            'business_id' => $this->businessB->id,
            'source_id' => $sourceB->id,
            'question' => 'What is your secret recipe?',
            'answer' => 'Special Italian herbs and oregano.',
            'is_active' => true,
        ]);

        $tokenA = $this->tokenService->generateToken($this->businessA->id, $this->conversationA->id);

        $response = $this->withHeader('Authorization', "Bearer {$tokenA}")
            ->postJson('/api/internal/v1/ai/tools/knowledge/search', [
                'query' => 'recipe',
            ]);

        // Must NOT leak Business B's FAQ
        $response->assertStatus(200)
            ->assertJsonPath('count', 0);

        // Searching Business A's FAQ
        $faqResponse = $this->withHeader('Authorization', "Bearer {$tokenA}")
            ->postJson('/api/internal/v1/ai/tools/knowledge/search', [
                'query' => 'Qasimabad',
            ]);

        $faqResponse->assertStatus(200)
            ->assertJsonPath('count', 1)
            ->assertJsonPath('results.0.title', 'Qasimabad delivery hoti hai?');
    }
}
