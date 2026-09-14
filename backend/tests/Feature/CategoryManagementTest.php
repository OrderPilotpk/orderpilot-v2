<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\MenuCategory;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CategoryManagementTest extends TestCase
{
    use RefreshDatabase;

    public function test_can_create_update_and_delete_menu_category(): void
    {
        $business = Business::create([
            'name' => 'Category Test Cafe',
            'slug' => 'category-test-cafe',
            'type' => 'restaurant',
        ]);
        $user = User::factory()->create();
        \App\Models\BusinessMember::create([
            'business_id' => $business->id,
            'user_id' => $user->id,
            'role' => 'owner',
        ]);

        // 1. Create Category
        $response = $this->actingAs($user)->postJson('/api/v1/restaurant/menu/categories', [
            'name' => 'Desserts & Shakes',
            'description' => 'Cold beverages and sweet desserts',
        ]);

        $response->assertStatus(201)
            ->assertJsonPath('data.name', 'Desserts & Shakes');

        $categoryId = $response->json('data.id');

        // 2. Update Category
        $updateResponse = $this->actingAs($user)->patchJson("/api/v1/restaurant/menu/categories/{$categoryId}", [
            'name' => 'Desserts & Cold Drinks',
        ]);

        // 3. Delete Category
        $deleteResponse = $this->actingAs($user)->deleteJson("/api/v1/restaurant/menu/categories/{$categoryId}");
        $deleteResponse->assertStatus(200);
        $this->assertDatabaseMissing('menu_categories', ['id' => $categoryId]);
    }

    public function test_created_category_is_associated_with_correct_user_business_and_retrieved_in_category_list(): void
    {
        // Create 2 businesses to ensure multi-tenancy isolation
        $business1 = Business::create(['name' => 'Old Cafe', 'slug' => 'old-cafe', 'type' => 'restaurant']);
        $business2 = Business::create(['name' => 'New Cafe', 'slug' => 'new-cafe', 'type' => 'restaurant']);

        $user2 = User::factory()->create();
        \App\Models\BusinessMember::create([
            'business_id' => $business2->id,
            'user_id' => $user2->id,
            'role' => 'owner',
        ]);

        // Create Category under user2's active session
        $createRes = $this->actingAs($user2)->postJson('/api/v1/restaurant/menu/categories', [
            'name' => 'Karahi Special',
            'description' => 'Fresh Mutton and Chicken Karahi',
        ]);

        $createRes->assertStatus(201);
        $createdId = $createRes->json('data.id');

        // Verify it was assigned to business2 (user's business), NOT business1
        $this->assertDatabaseHas('menu_categories', [
            'id' => $createdId,
            'business_id' => $business2->id,
            'name' => 'Karahi Special',
        ]);

        // Verify GET /restaurant/menu/categories returns the newly created category
        $listRes = $this->actingAs($user2)->getJson('/api/v1/restaurant/menu/categories');
        $listRes->assertStatus(200)
            ->assertJsonFragment(['name' => 'Karahi Special']);
    }

    public function test_duplicate_category_names_are_rejected_with_validation_error(): void
    {
        $business = Business::create(['name' => 'Duplicate Test Cafe', 'slug' => 'dup-cafe', 'type' => 'restaurant']);
        $user = User::factory()->create();
        \App\Models\BusinessMember::create([
            'business_id' => $business->id,
            'user_id' => $user->id,
            'role' => 'owner',
        ]);

        // 1. Create initial category "BBQ & Grills"
        $this->actingAs($user)->postJson('/api/v1/restaurant/menu/categories', [
            'name' => 'BBQ & Grills',
        ])->assertStatus(201);

        // 2. Attempt duplicate creation with different casing "bbq & grills"
        $dupRes = $this->actingAs($user)->postJson('/api/v1/restaurant/menu/categories', [
            'name' => 'bbq & grills',
        ]);

        $dupRes->assertStatus(422)
            ->assertJsonPath('error.code', 'VALIDATION_ERROR')
            ->assertJsonPath('error.details.name.0', 'A category with this name already exists.');

        // 3. Create second category "Beverages"
        $bevRes = $this->actingAs($user)->postJson('/api/v1/restaurant/menu/categories', [
            'name' => 'Beverages',
        ])->assertStatus(201);
        $bevId = $bevRes->json('data.id');

        // 4. Attempt updating "Beverages" name to existing "BBQ & GRILLS"
        $updateDupRes = $this->actingAs($user)->patchJson("/api/v1/restaurant/menu/categories/{$bevId}", [
            'name' => 'BBQ & GRILLS',
        ]);

        $updateDupRes->assertStatus(422)
            ->assertJsonPath('error.code', 'VALIDATION_ERROR')
            ->assertJsonPath('error.details.name.0', 'A category with this name already exists.');
    }
}
