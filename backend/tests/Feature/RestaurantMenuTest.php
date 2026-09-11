<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\BusinessMember;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RestaurantMenuTest extends TestCase
{
    use RefreshDatabase;

    private User $user;
    private Business $business;
    private string $token;
    private MenuCategory $category;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
        $this->business = Business::create([
            'name' => 'Kebab King',
            'slug' => 'kebab-king',
            'type' => 'restaurant',
        ]);
        BusinessMember::create([
            'business_id' => $this->business->id,
            'user_id' => $this->user->id,
            'role' => 'owner',
        ]);
        $this->token = $this->user->createToken('test')->plainTextToken;

        $this->category = MenuCategory::create([
            'business_id' => $this->business->id,
            'name' => 'BBQ Rolls',
            'sort_order' => 1,
            'is_active' => true,
        ]);
    }

    public function test_can_create_menu_item_with_variants_and_addons(): void
    {
        $response = $this->withHeader('Authorization', "Bearer {$this->token}")
            ->withHeader('X-Business-Id', $this->business->id)
            ->postJson('/api/v1/restaurant/menu', [
                'category_id' => $this->category->id,
                'name' => 'Chicken Bihari Roll',
                'description' => 'Melt-in-mouth chicken strips wrapped in a paratha.',
                'price' => 350.00,
                'variants' => [
                    ['name' => 'Regular', 'price_override' => 350.00],
                    ['name' => 'Jumbo', 'price_override' => 450.00],
                ],
                'add_ons' => [
                    ['name' => 'Cheese Slice', 'price' => 50.00],
                    ['name' => 'Garlic Mayo', 'price' => 30.00],
                ],
            ]);

        $response->assertStatus(201)
            ->assertJsonPath('data.name', 'Chicken Bihari Roll')
            ->assertJsonCount(2, 'data.variants')
            ->assertJsonCount(2, 'data.add_ons');

        $this->assertDatabaseHas('menu_items', [
            'business_id' => $this->business->id,
            'name' => 'Chicken Bihari Roll',
        ]);
    }

    public function test_can_update_and_delete_menu_item(): void
    {
        $item = MenuItem::create([
            'business_id' => $this->business->id,
            'category_id' => $this->category->id,
            'name' => 'Beef Roll',
            'price' => 380.00,
        ]);

        $updateResponse = $this->withHeader('Authorization', "Bearer {$this->token}")
            ->withHeader('X-Business-Id', $this->business->id)
            ->patchJson("/api/v1/restaurant/menu/{$item->id}", [
                'price' => 420.00,
                'name' => 'Special Beef Roll',
            ]);

        $updateResponse->assertStatus(200)
            ->assertJsonPath('data.price', '420.00')
            ->assertJsonPath('data.name', 'Special Beef Roll');

        $deleteResponse = $this->withHeader('Authorization', "Bearer {$this->token}")
            ->withHeader('X-Business-Id', $this->business->id)
            ->deleteJson("/api/v1/restaurant/menu/{$item->id}");

        $deleteResponse->assertStatus(200);
        $this->assertDatabaseMissing('menu_items', ['id' => $item->id]);
    }
}
