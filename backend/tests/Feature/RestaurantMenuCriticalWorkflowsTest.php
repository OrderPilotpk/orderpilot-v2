<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\BusinessMember;
use App\Models\MenuCategory;
use App\Models\MenuDeal;
use App\Models\MenuItem;
use App\Models\MenuItemAddOn;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RestaurantMenuCriticalWorkflowsTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private Business $businessA;

    private Business $businessB;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();

        $this->businessA = Business::create([
            'name' => 'Burger House A',
            'slug' => 'burger-house-a',
            'type' => 'restaurant',
            'is_active' => true,
        ]);

        $this->businessB = Business::create([
            'name' => 'Pizza House B',
            'slug' => 'pizza-house-b',
            'type' => 'restaurant',
            'is_active' => true,
        ]);

        $this->owner = User::factory()->create();

        BusinessMember::create([
            'business_id' => $this->businessA->id,
            'user_id' => $this->owner->id,
            'role' => 'owner',
        ]);

        $this->token = $this->owner->createToken('test')->plainTextToken;
    }

    private function authHeaders(string $businessId): array
    {
        return [
            'Authorization' => "Bearer {$this->token}",
            'X-Business-Id' => $businessId,
        ];
    }

    /** TASK 1: Add-on Creation & Attachment endpoint */
    public function test_can_attach_addon_to_multiple_dishes_with_canonical_pricing(): void
    {
        $cat = MenuCategory::create(['business_id' => $this->businessA->id, 'name' => 'Mains']);
        $dish1 = MenuItem::create(['business_id' => $this->businessA->id, 'category_id' => $cat->id, 'name' => 'Zinger Burger', 'price' => 500]);
        $dish2 = MenuItem::create(['business_id' => $this->businessA->id, 'category_id' => $cat->id, 'name' => 'Beef Burger', 'price' => 600]);

        $addonItem = MenuItem::create(['business_id' => $this->businessA->id, 'category_id' => $cat->id, 'name' => 'Extra Cheese', 'price' => 100]);

        $res = $this->postJson('/api/v1/restaurant/menu/add-ons/attach', [
            'addon_item_id' => $addonItem->id,
            'parent_item_ids' => [$dish1->id, $dish2->id],
        ], $this->authHeaders($this->businessA->id));

        $res->assertStatus(200);
        $res->assertJsonPath('data.attached_count', 2);

        $this->assertDatabaseHas('menu_item_add_ons', [
            'business_id' => $this->businessA->id,
            'item_id' => $dish1->id,
            'addon_item_id' => $addonItem->id,
            'price' => 100.00,
        ]);
        $this->assertDatabaseHas('menu_item_add_ons', [
            'business_id' => $this->businessA->id,
            'item_id' => $dish2->id,
            'addon_item_id' => $addonItem->id,
            'price' => 100.00,
        ]);

        // Idempotency: Re-attaching does not fail or duplicate
        $res2 = $this->postJson('/api/v1/restaurant/menu/add-ons/attach', [
            'addon_item_id' => $addonItem->id,
            'parent_item_ids' => [$dish1->id],
        ], $this->authHeaders($this->businessA->id));

        $res2->assertStatus(200);
        $res2->assertJsonPath('data.skipped_count', 1);
        $this->assertEquals(1, MenuItemAddOn::where('item_id', $dish1->id)->where('addon_item_id', $addonItem->id)->count());
    }

    public function test_cannot_attach_addon_to_itself(): void
    {
        $cat = MenuCategory::create(['business_id' => $this->businessA->id, 'name' => 'Mains']);
        $dish = MenuItem::create(['business_id' => $this->businessA->id, 'category_id' => $cat->id, 'name' => 'Zinger Burger', 'price' => 500]);

        $res = $this->postJson('/api/v1/restaurant/menu/add-ons/attach', [
            'addon_item_id' => $dish->id,
            'parent_item_ids' => [$dish->id],
        ], $this->authHeaders($this->businessA->id));

        $res->assertStatus(422);
    }

    public function test_cannot_attach_cross_tenant_addon(): void
    {
        $catA = MenuCategory::create(['business_id' => $this->businessA->id, 'name' => 'Mains A']);
        $dishA = MenuItem::create(['business_id' => $this->businessA->id, 'category_id' => $catA->id, 'name' => 'Zinger A', 'price' => 500]);

        $catB = MenuCategory::create(['business_id' => $this->businessB->id, 'name' => 'Mains B']);
        $addonB = MenuItem::create(['business_id' => $this->businessB->id, 'category_id' => $catB->id, 'name' => 'Sauce B', 'price' => 50]);

        $res = $this->postJson('/api/v1/restaurant/menu/add-ons/attach', [
            'addon_item_id' => $addonB->id,
            'parent_item_ids' => [$dishA->id],
        ], $this->authHeaders($this->businessA->id));

        $res->assertStatus(422);
    }

    /** TASK 3 / 5: Relational and Legacy Detach behavior */
    public function test_relational_detach_from_all_items_preserves_catalog_item(): void
    {
        $cat = MenuCategory::create(['business_id' => $this->businessA->id, 'name' => 'Mains']);
        $dish1 = MenuItem::create(['business_id' => $this->businessA->id, 'category_id' => $cat->id, 'name' => 'Dish 1', 'price' => 500]);
        $dish2 = MenuItem::create(['business_id' => $this->businessA->id, 'category_id' => $cat->id, 'name' => 'Dish 2', 'price' => 600]);
        $addonItem = MenuItem::create(['business_id' => $this->businessA->id, 'category_id' => $cat->id, 'name' => 'Cheese', 'price' => 100]);

        MenuItemAddOn::create(['business_id' => $this->businessA->id, 'item_id' => $dish1->id, 'addon_item_id' => $addonItem->id, 'name' => 'Cheese', 'price' => 100]);
        MenuItemAddOn::create(['business_id' => $this->businessA->id, 'item_id' => $dish2->id, 'addon_item_id' => $addonItem->id, 'name' => 'Cheese', 'price' => 100]);

        $res = $this->postJson('/api/v1/restaurant/menu/add-ons/detach', [
            'addon_id' => $addonItem->id,
        ], $this->authHeaders($this->businessA->id));

        $res->assertStatus(200);
        $this->assertEquals(0, MenuItemAddOn::where('addon_item_id', $addonItem->id)->count());
        // Underlying catalog item must remain intact
        $this->assertDatabaseHas('menu_items', ['id' => $addonItem->id]);
    }

    public function test_legacy_detach_with_parent_id_only_detaches_targeted_relationship(): void
    {
        $cat = MenuCategory::create(['business_id' => $this->businessA->id, 'name' => 'Mains']);
        $dish1 = MenuItem::create(['business_id' => $this->businessA->id, 'category_id' => $cat->id, 'name' => 'Burger', 'price' => 500]);
        $dish2 = MenuItem::create(['business_id' => $this->businessA->id, 'category_id' => $cat->id, 'name' => 'Roll', 'price' => 400]);

        $legacy1 = MenuItemAddOn::create(['business_id' => $this->businessA->id, 'item_id' => $dish1->id, 'addon_item_id' => null, 'name' => 'Mayo', 'price' => 40]);
        $legacy2 = MenuItemAddOn::create(['business_id' => $this->businessA->id, 'item_id' => $dish2->id, 'addon_item_id' => null, 'name' => 'Mayo', 'price' => 40]);

        $res = $this->postJson('/api/v1/restaurant/menu/add-ons/detach', [
            'addon_id' => $legacy1->id,
            'parent_item_id' => $dish1->id,
        ], $this->authHeaders($this->businessA->id));

        $res->assertStatus(200);
        $this->assertDatabaseMissing('menu_item_add_ons', ['id' => $legacy1->id]);
        $this->assertDatabaseHas('menu_item_add_ons', ['id' => $legacy2->id]);
    }

    /** TASK 4: Deal Groups Persistence */
    public function test_can_create_and_persist_empty_deal_group(): void
    {
        $res = $this->postJson('/api/v1/restaurant/menu/deals/groups', [
            'name' => 'Weekend Specials',
        ], $this->authHeaders($this->businessA->id));

        $res->assertStatus(201);
        $res->assertJsonPath('data.name', 'Weekend Specials');

        $this->assertDatabaseHas('menu_deal_groups', [
            'business_id' => $this->businessA->id,
            'name' => 'Weekend Specials',
        ]);

        $listRes = $this->getJson('/api/v1/restaurant/menu/deals/groups', $this->authHeaders($this->businessA->id));
        $listRes->assertStatus(200);
        $this->assertContains('Weekend Specials', $listRes->json('data'));

        // Case-insensitive duplicate is rejected
        $dupRes = $this->postJson('/api/v1/restaurant/menu/deals/groups', [
            'name' => 'weekend specials',
        ], $this->authHeaders($this->businessA->id));

        $dupRes->assertStatus(422);
    }

    public function test_rename_and_delete_deal_group_with_deals(): void
    {
        $this->postJson('/api/v1/restaurant/menu/deals/groups', [
            'name' => 'Family Combos',
        ], $this->authHeaders($this->businessA->id));

        $deal = MenuDeal::create([
            'business_id' => $this->businessA->id,
            'name' => 'Mega Box',
            'price' => 1500,
            'group_name' => 'Family Combos',
        ]);

        // Rename group
        $renameRes = $this->postJson('/api/v1/restaurant/menu/deals/groups/rename', [
            'old_group' => 'Family Combos',
            'new_group' => 'Big Family Combos',
        ], $this->authHeaders($this->businessA->id));

        $renameRes->assertStatus(200);
        $this->assertDatabaseHas('menu_deal_groups', ['business_id' => $this->businessA->id, 'name' => 'Big Family Combos']);
        $this->assertDatabaseHas('menu_deals', ['id' => $deal->id, 'group_name' => 'Big Family Combos']);

        // Delete group without deleting deals reassigns to Special Deals
        $delRes = $this->postJson('/api/v1/restaurant/menu/deals/groups/delete', [
            'group_name' => 'Big Family Combos',
            'delete_deals' => false,
        ], $this->authHeaders($this->businessA->id));

        $delRes->assertStatus(200);
        $this->assertDatabaseMissing('menu_deal_groups', ['business_id' => $this->businessA->id, 'name' => 'Big Family Combos']);
        $this->assertDatabaseHas('menu_deals', ['id' => $deal->id, 'group_name' => 'Special Deals']);

        // Cannot delete Special Deals default group
        $delDefRes = $this->postJson('/api/v1/restaurant/menu/deals/groups/delete', [
            'group_name' => 'Special Deals',
            'delete_deals' => false,
        ], $this->authHeaders($this->businessA->id));

        $delDefRes->assertStatus(422);
    }

    public function test_deal_groups_tenant_isolation(): void
    {
        $this->postJson('/api/v1/restaurant/menu/deals/groups', [
            'name' => 'Tenant A Group',
        ], $this->authHeaders($this->businessA->id));

        // Group not visible to business B
        $listB = $this->getJson('/api/v1/restaurant/menu/deals/groups', [
            'Authorization' => "Bearer {$this->token}",
            'X-Business-Id' => $this->businessB->id,
        ]);
        $this->assertNotContains('Tenant A Group', $listB->json('data') ?? []);
    }

    public function test_addon_item_creation_edit_and_pricing_sync_to_attached_dishes(): void
    {
        $cat = MenuCategory::create(['business_id' => $this->businessA->id, 'name' => 'Sides']);
        $dish = MenuItem::create(['business_id' => $this->businessA->id, 'category_id' => $cat->id, 'name' => 'Zinger Burger', 'price' => 500]);

        // 1. Create add-on with is_addon = true
        $createRes = $this->postJson('/api/v1/restaurant/menu', [
            'name' => 'Extra Dip Sauce',
            'price' => 70,
            'category_id' => $cat->id,
            'is_addon' => true,
        ], $this->authHeaders($this->businessA->id));

        $createRes->assertStatus(201);
        $addonId = $createRes->json('data.id');
        $this->assertTrue($createRes->json('data.is_addon'));

        // 2. Attach to dish
        $attachRes = $this->postJson('/api/v1/restaurant/menu/add-ons/attach', [
            'addon_item_id' => $addonId,
            'parent_item_ids' => [$dish->id],
        ], $this->authHeaders($this->businessA->id));
        $attachRes->assertStatus(200);

        // 3. Edit add-on price from 70 to 95
        $updateRes = $this->patchJson("/api/v1/restaurant/menu/{$addonId}", [
            'price' => 95,
            'name' => 'Garlic Dip Sauce',
        ], $this->authHeaders($this->businessA->id));

        $updateRes->assertStatus(200);
        $this->assertEquals(95.00, (float) $updateRes->json('data.price'));
        $this->assertEquals('Garlic Dip Sauce', $updateRes->json('data.name'));

        // 4. Verify parent dish reflects updated add-on price and name
        $itemsRes = $this->getJson('/api/v1/restaurant/menu/items', $this->authHeaders($this->businessA->id));
        $itemsRes->assertStatus(200);

        $parentInList = collect($itemsRes->json('data'))->firstWhere('id', $dish->id);
        $this->assertNotNull($parentInList);
        $this->assertCount(1, $parentInList['add_ons']);
        $this->assertEquals($addonId, $parentInList['add_ons'][0]['addon_item_id']);
        $this->assertEquals(95.00, (float) $parentInList['add_ons'][0]['price']);
        $this->assertEquals('Garlic Dip Sauce', $parentInList['add_ons'][0]['name']);
    }
}
