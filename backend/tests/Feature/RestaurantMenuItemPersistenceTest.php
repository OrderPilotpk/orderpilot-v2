<?php

namespace Tests\Feature;

use App\Domain\Restaurant\Services\CatalogSearchService;
use App\Models\Business;
use App\Models\BusinessMember;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\MenuItemAddOn;
use App\Models\MenuItemVariant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RestaurantMenuItemPersistenceTest extends TestCase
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
            'name' => 'Burger Lab',
            'slug' => 'burger-lab',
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
            'name' => 'Burgers',
            'sort_order' => 1,
            'is_active' => true,
        ]);
    }

    /**
     * TEST A: Variant DB round-trip (Create with Single & Double -> Reopen -> Remove Double -> Reopen -> Verify only Single)
     */
    public function test_variant_complete_database_round_trip(): void
    {
        // 1. Create with Single (650) and Double (900)
        $createRes = $this->withHeader('Authorization', "Bearer {$this->token}")
            ->withHeader('X-Business-Id', $this->business->id)
            ->postJson('/api/v1/restaurant/menu', [
                'category_id' => $this->category->id,
                'name' => 'Smash Burger',
                'price' => 650.00,
                'variants' => [
                    ['name' => 'Single', 'price_override' => 650.00],
                    ['name' => 'Double', 'price_override' => 900.00],
                ],
            ]);

        $createRes->assertStatus(201);
        $itemId = $createRes->json('data.id');

        // Verify DB rows created
        $this->assertEquals(2, MenuItemVariant::where('item_id', $itemId)->count());

        // 2. Reload/Reopen: GET /restaurant/menu/{id}
        $reopenRes = $this->withHeader('Authorization', "Bearer {$this->token}")
            ->withHeader('X-Business-Id', $this->business->id)
            ->getJson("/api/v1/restaurant/menu/{$itemId}");

        $reopenRes->assertStatus(200);
        $variants = $reopenRes->json('data.variants');
        $this->assertCount(2, $variants);
        $this->assertEquals('Single', $variants[0]['name']);
        $this->assertEquals(650.00, (float) $variants[0]['price_override']);
        $this->assertEquals('Double', $variants[1]['name']);
        $this->assertEquals(900.00, (float) $variants[1]['price_override']);

        $singleVariantId = $variants[0]['id'];

        // 3. Remove Double: update with only Single
        $updateRes = $this->withHeader('Authorization', "Bearer {$this->token}")
            ->withHeader('X-Business-Id', $this->business->id)
            ->patchJson("/api/v1/restaurant/menu/{$itemId}", [
                'variants' => [
                    ['id' => $singleVariantId, 'name' => 'Single', 'price_override' => 650.00],
                ],
            ]);

        $updateRes->assertStatus(200);

        // 4. Reload/Reopen again: verify only Single exists in DB and API response
        $reopenAfterRemoval = $this->withHeader('Authorization', "Bearer {$this->token}")
            ->withHeader('X-Business-Id', $this->business->id)
            ->getJson("/api/v1/restaurant/menu/{$itemId}");

        $reopenAfterRemoval->assertStatus(200);
        $remainingVariants = $reopenAfterRemoval->json('data.variants');
        $this->assertCount(1, $remainingVariants);
        $this->assertEquals('Single', $remainingVariants[0]['name']);

        $this->assertEquals(1, MenuItemVariant::where('item_id', $itemId)->count());
        $this->assertDatabaseMissing('menu_item_variants', [
            'item_id' => $itemId,
            'name' => 'Double',
        ]);
    }

    /**
     * TEST B: Add-on DB round-trip (Add real add-on -> Reopen -> Remove -> Reopen -> Verify removed)
     */
    public function test_addon_complete_database_round_trip(): void
    {
        // 1. Create item without add-ons
        $createRes = $this->withHeader('Authorization', "Bearer {$this->token}")
            ->withHeader('X-Business-Id', $this->business->id)
            ->postJson('/api/v1/restaurant/menu', [
                'category_id' => $this->category->id,
                'name' => 'Crispy Zinger',
                'price' => 550.00,
            ]);

        $itemId = $createRes->json('data.id');

        // 2. Add one real relational add-on: "Extra Cheese" (80)
        $cheeseItem = MenuItem::create([
            'business_id' => $this->business->id,
            'category_id' => $this->category->id,
            'name' => 'Extra Cheese',
            'price' => 80.00,
            'is_available' => true,
        ]);

        $addRes = $this->withHeader('Authorization', "Bearer {$this->token}")
            ->withHeader('X-Business-Id', $this->business->id)
            ->patchJson("/api/v1/restaurant/menu/{$itemId}", [
                'add_ons' => [
                    ['addon_item_id' => $cheeseItem->id, 'name' => 'Extra Cheese', 'price' => 80.00],
                ],
            ]);

        $addRes->assertStatus(200);
        $this->assertEquals(1, MenuItemAddOn::where('item_id', $itemId)->count());

        // 3. Reload/Reopen: verify add-on present
        $reopenRes = $this->withHeader('Authorization', "Bearer {$this->token}")
            ->withHeader('X-Business-Id', $this->business->id)
            ->getJson("/api/v1/restaurant/menu/{$itemId}");

        $reopenRes->assertStatus(200);
        $addOns = $reopenRes->json('data.add_ons');
        $this->assertCount(1, $addOns);
        $this->assertEquals('Extra Cheese', $addOns[0]['name']);
        $this->assertEquals(80.00, (float) $addOns[0]['price']);

        // 4. Remove it: update with empty add_ons array
        $removeRes = $this->withHeader('Authorization', "Bearer {$this->token}")
            ->withHeader('X-Business-Id', $this->business->id)
            ->patchJson("/api/v1/restaurant/menu/{$itemId}", [
                'add_ons' => [],
            ]);

        $removeRes->assertStatus(200);

        // 5. Reload/Reopen: verify removed
        $reopenAfterRemoval = $this->withHeader('Authorization', "Bearer {$this->token}")
            ->withHeader('X-Business-Id', $this->business->id)
            ->getJson("/api/v1/restaurant/menu/{$itemId}");

        $reopenAfterRemoval->assertStatus(200);
        $this->assertCount(0, $reopenAfterRemoval->json('data.add_ons'));
        $this->assertEquals(0, MenuItemAddOn::where('item_id', $itemId)->count());
    }

    /**
     * TEST C & D: Image URL Change and Removal (Existing URL -> Replace URL -> Reopen -> Clear URL -> DB image_url null -> Reopen empty)
     */
    public function test_image_change_and_removal_database_round_trip(): void
    {
        // 1. Create with initial image URL
        $createRes = $this->withHeader('Authorization', "Bearer {$this->token}")
            ->withHeader('X-Business-Id', $this->business->id)
            ->postJson('/api/v1/restaurant/menu', [
                'category_id' => $this->category->id,
                'name' => 'Fajita Pizza',
                'price' => 1200.00,
                'image_url' => 'https://images.unsplash.com/photo-1568901346375-23c9450c58cd',
            ]);

        $itemId = $createRes->json('data.id');
        $this->assertDatabaseHas('menu_items', [
            'id' => $itemId,
            'image_url' => 'https://images.unsplash.com/photo-1568901346375-23c9450c58cd',
        ]);

        // 2. Replace URL with new URL
        $updateRes = $this->withHeader('Authorization', "Bearer {$this->token}")
            ->withHeader('X-Business-Id', $this->business->id)
            ->patchJson("/api/v1/restaurant/menu/{$itemId}", [
                'image_url' => 'https://images.unsplash.com/photo-1513104890138-7c749659a591',
            ]);

        $updateRes->assertStatus(200);
        $this->assertEquals('https://images.unsplash.com/photo-1513104890138-7c749659a591', $updateRes->json('data.image_url'));

        // Reopen: verify replaced URL
        $reopenRes = $this->withHeader('Authorization', "Bearer {$this->token}")
            ->withHeader('X-Business-Id', $this->business->id)
            ->getJson("/api/v1/restaurant/menu/{$itemId}");

        $this->assertEquals('https://images.unsplash.com/photo-1513104890138-7c749659a591', $reopenRes->json('data.image_url'));

        // 3. Clear image URL: send null
        $clearRes = $this->withHeader('Authorization', "Bearer {$this->token}")
            ->withHeader('X-Business-Id', $this->business->id)
            ->patchJson("/api/v1/restaurant/menu/{$itemId}", [
                'image_url' => null,
            ]);

        $clearRes->assertStatus(200);
        $this->assertNull($clearRes->json('data.image_url'));

        // 4. Verify DB has NULL
        $dbItem = MenuItem::find($itemId);
        $this->assertNull($dbItem->image_url);

        // 5. Reopen: verify field is null
        $reopenAfterClear = $this->withHeader('Authorization', "Bearer {$this->token}")
            ->withHeader('X-Business-Id', $this->business->id)
            ->getJson("/api/v1/restaurant/menu/{$itemId}");

        $this->assertNull($reopenAfterClear->json('data.image_url'));
    }

    /**
     * TEST E: No Regressions on core fields (name, description, category, price, availability)
     */
    public function test_core_item_fields_persist_accurately(): void
    {
        $createRes = $this->withHeader('Authorization', "Bearer {$this->token}")
            ->withHeader('X-Business-Id', $this->business->id)
            ->postJson('/api/v1/restaurant/menu', [
                'category_id' => $this->category->id,
                'name' => 'Original Burger',
                'description' => 'Original beef patty with sauce',
                'price' => 700.00,
                'is_available' => true,
            ]);

        $itemId = $createRes->json('data.id');

        $newCategory = MenuCategory::create([
            'business_id' => $this->business->id,
            'name' => 'Specialties',
            'sort_order' => 2,
        ]);

        $updateRes = $this->withHeader('Authorization', "Bearer {$this->token}")
            ->withHeader('X-Business-Id', $this->business->id)
            ->patchJson("/api/v1/restaurant/menu/{$itemId}", [
                'name' => 'Updated Burger Name',
                'description' => 'Updated description text',
                'category_id' => $newCategory->id,
                'price' => 750.00,
                'is_available' => false,
            ]);

        $updateRes->assertStatus(200)
            ->assertJsonPath('data.name', 'Updated Burger Name')
            ->assertJsonPath('data.description', 'Updated description text')
            ->assertJsonPath('data.category_id', $newCategory->id)
            ->assertJsonPath('data.price', '750.00')
            ->assertJsonPath('data.is_available', false);

        $reopenRes = $this->withHeader('Authorization', "Bearer {$this->token}")
            ->withHeader('X-Business-Id', $this->business->id)
            ->getJson("/api/v1/restaurant/menu/{$itemId}");

        $reopenRes->assertStatus(200)
            ->assertJsonPath('data.name', 'Updated Burger Name')
            ->assertJsonPath('data.description', 'Updated description text')
            ->assertJsonPath('data.category_id', $newCategory->id)
            ->assertJsonPath('data.price', '750.00')
            ->assertJsonPath('data.is_available', false);
    }

    /**
     * TEST E: AI details complete database round-trip, update, clear, and catalog exposure
     */
    public function test_ai_details_complete_lifecycle_and_catalog_exposure(): void
    {
        // 1. Create with full AI details
        $createRes = $this->withHeader('Authorization', "Bearer {$this->token}")
            ->withHeader('X-Business-Id', $this->business->id)
            ->postJson('/api/v1/restaurant/menu', [
                'category_id' => $this->category->id,
                'name' => 'Signature Spicy Burger',
                'description' => 'Crispy fried chicken with ghost pepper sauce',
                'price' => 850.00,
                'aliases' => ['ghost burger', 'fire burger'],
                'ingredients' => ['Crispy Chicken', 'Ghost Pepper Glaze', 'Brioche Bun'],
                'spice_level' => 'hot',
                'dietary_type' => 'halal',
                'serving_size' => '1 person',
                'prep_time_minutes' => 15,
            ]);

        $createRes->assertStatus(201);
        $itemId = $createRes->json('data.id');

        // Verify DB
        $this->assertDatabaseHas('menu_items', [
            'id' => $itemId,
            'spice_level' => 'hot',
            'dietary_type' => 'halal',
            'serving_size' => '1 person',
            'prep_time_minutes' => 15,
        ]);

        // Verify GET
        $getRes = $this->withHeader('Authorization', "Bearer {$this->token}")
            ->withHeader('X-Business-Id', $this->business->id)
            ->getJson("/api/v1/restaurant/menu/{$itemId}");

        $getRes->assertStatus(200)
            ->assertJsonPath('data.aliases', ['ghost burger', 'fire burger'])
            ->assertJsonPath('data.ingredients', ['Crispy Chicken', 'Ghost Pepper Glaze', 'Brioche Bun'])
            ->assertJsonPath('data.spice_level', 'hot')
            ->assertJsonPath('data.dietary_type', 'halal')
            ->assertJsonPath('data.serving_size', '1 person')
            ->assertJsonPath('data.prep_time_minutes', 15);

        // 2. Update AI details
        $updateRes = $this->withHeader('Authorization', "Bearer {$this->token}")
            ->withHeader('X-Business-Id', $this->business->id)
            ->patchJson("/api/v1/restaurant/menu/{$itemId}", [
                'aliases' => ['mild burger', 'classic zinger'],
                'ingredients' => ['Crispy Chicken', 'Garlic Mayo'],
                'spice_level' => 'mild',
                'serving_size' => '2 persons',
                'prep_time_minutes' => 12,
            ]);

        $updateRes->assertStatus(200)
            ->assertJsonPath('data.aliases', ['mild burger', 'classic zinger'])
            ->assertJsonPath('data.spice_level', 'mild')
            ->assertJsonPath('data.serving_size', '2 persons')
            ->assertJsonPath('data.prep_time_minutes', 12);

        // 3. Clear AI details
        $clearRes = $this->withHeader('Authorization', "Bearer {$this->token}")
            ->withHeader('X-Business-Id', $this->business->id)
            ->patchJson("/api/v1/restaurant/menu/{$itemId}", [
                'aliases' => [],
                'ingredients' => [],
                'spice_level' => null,
                'dietary_type' => null,
                'serving_size' => null,
                'prep_time_minutes' => null,
            ]);

        $clearRes->assertStatus(200)
            ->assertJsonPath('data.spice_level', null)
            ->assertJsonPath('data.dietary_type', null)
            ->assertJsonPath('data.serving_size', null)
            ->assertJsonPath('data.prep_time_minutes', null);

        // 4. Test Catalog Search exposure & Alias matching
        $this->withHeader('Authorization', "Bearer {$this->token}")
            ->withHeader('X-Business-Id', $this->business->id)
            ->patchJson("/api/v1/restaurant/menu/{$itemId}", [
                'aliases' => ['dragon zinger'],
                'ingredients' => ['Chicken', 'Dragon Sauce'],
                'spice_level' => 'hot',
                'dietary_type' => 'halal',
                'serving_size' => '1 person',
                'prep_time_minutes' => 10,
            ]);

        $catalogService = app(CatalogSearchService::class);
        $searchItems = $catalogService->search((string) $this->business->id, 'dragon');

        $found = collect($searchItems)->firstWhere('id', (string) $itemId);
        $this->assertNotNull($found, 'Item must be found in catalog via alias');
        $this->assertEquals(['dragon zinger'], $found['aliases']);
        $this->assertEquals(['Chicken', 'Dragon Sauce'], $found['ingredients']);
        $this->assertEquals('hot', $found['spice_level']);
        $this->assertEquals('halal', $found['dietary_type']);
        $this->assertEquals('1 person', $found['serving_size']);
        $this->assertEquals(10, $found['prep_time_minutes']);
    }
}
