<?php

namespace Tests\Feature;

use App\Domain\Restaurant\Services\CatalogSearchService;
use App\Models\Business;
use App\Models\Conversation;
use App\Models\Customer;
use App\Models\MenuCategory;
use App\Models\MenuFlyer;
use App\Models\MenuItem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MenuResolutionTest extends TestCase
{
    use RefreshDatabase;

    protected Business $business;
    protected Conversation $conversation;
    protected CatalogSearchService $catalogService;

    protected function setUp(): void
    {
        parent::setUp();

        $this->catalogService = app(CatalogSearchService::class);

        $this->business = Business::create([
            'name' => 'Test Grill & Cafe',
            'slug' => 'test-grill-' . uniqid(),
            'type' => 'restaurant',
        ]);

        $customer = Customer::create([
            'business_id' => $this->business->id,
            'name' => 'John Customer',
            'phone' => '+923001234567',
        ]);

        $this->conversation = Conversation::create([
            'business_id' => $this->business->id,
            'customer_id' => $customer->id,
            'channel' => 'whatsapp',
            'status' => 'open',
            'handling_mode' => 'ai',
        ]);

        // Create categories & items
        $category = MenuCategory::create([
            'business_id' => $this->business->id,
            'name' => 'Burgers',
            'sort_order' => 1,
            'is_active' => true,
        ]);

        MenuItem::create([
            'business_id' => $this->business->id,
            'category_id' => $category->id,
            'name' => 'Zinger Deluxe',
            'description' => 'Crispy fried chicken burger',
            'price' => 550.00,
            'is_available' => true,
        ]);
    }

    public function test_returns_text_menu_when_no_flyers_uploaded()
    {
        // Ensure 0 flyers exist
        $this->assertEquals(0, MenuFlyer::where('business_id', $this->business->id)->count());

        $result = $this->catalogService->browse($this->business->id);

        $this->assertFalse($result['has_flyer_images']);
        $this->assertEquals(0, $result['flyer_count']);
        $this->assertEmpty($result['flyer_images']);
        $this->assertStringContainsString('Zinger Deluxe', $result['text_menu']);
        $this->assertStringContainsString('PKR 550', $result['text_menu']);
    }

    public function test_returns_flyer_images_when_flyers_exist()
    {
        \Illuminate\Support\Facades\Storage::fake('public');
        \Illuminate\Support\Facades\Storage::disk('public')->put('menu-flyers/main_menu_front.jpg', 'fake-image');
        \Illuminate\Support\Facades\Storage::disk('public')->put('menu-flyers/main_menu_back.pdf', 'fake-pdf');

        // Upload 2 flyers
        $flyer1 = MenuFlyer::create([
            'business_id' => $this->business->id,
            'original_name' => 'main_menu_front.jpg',
            'file_path' => 'menu-flyers/main_menu_front.jpg',
            'file_url' => 'http://localhost/storage/menu-flyers/main_menu_front.jpg',
            'file_size' => 1200000,
            'mime_type' => 'image/jpeg',
            'extension' => 'jpg',
            'status' => 'ready',
        ]);

        $flyer2 = MenuFlyer::create([
            'business_id' => $this->business->id,
            'original_name' => 'main_menu_back.pdf',
            'file_path' => 'menu-flyers/main_menu_back.pdf',
            'file_url' => 'http://localhost/storage/menu-flyers/main_menu_back.pdf',
            'file_size' => 850000,
            'mime_type' => 'application/pdf',
            'extension' => 'pdf',
            'status' => 'ready',
        ]);

        $result = $this->catalogService->browse($this->business->id);

        $this->assertTrue($result['has_flyer_images']);
        $this->assertEquals(2, $result['flyer_count']);
        $this->assertCount(2, $result['flyer_images']);
        $this->assertEquals('main_menu_front.jpg', $result['flyer_images'][1]['name']);
        $this->assertStringContainsString('/storage/menu-flyers/main_menu_front.jpg', $result['flyer_images'][1]['url']);
    }

    public function test_browse_catalog_tool_returns_correct_payload()
    {
        \Illuminate\Support\Facades\Storage::fake('public');
        \Illuminate\Support\Facades\Storage::disk('public')->put('menu-flyers/flyer_spec.jpg', 'fake-image');

        MenuFlyer::create([
            'business_id' => $this->business->id,
            'original_name' => 'flyer_spec.jpg',
            'file_path' => 'menu-flyers/flyer_spec.jpg',
            'file_url' => 'http://localhost/storage/menu-flyers/flyer_spec.jpg',
            'file_size' => 900000,
            'mime_type' => 'image/jpeg',
            'extension' => 'jpg',
            'status' => 'ready',
        ]);

        $tool = app(\App\Domain\AI\Tools\BrowseCatalogTool::class);
        $result = $tool->execute([], ['business_id' => $this->business->id]);

        $this->assertTrue($result['has_flyer_images']);
        $this->assertEquals(1, $result['flyer_count']);
    }
}
