<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\BusinessMember;
use App\Models\MenuCategory;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CapabilityEnforcementTest extends TestCase
{
    use RefreshDatabase;

    public function test_salon_workspace_cannot_access_restaurant_menu(): void
    {
        $user = User::factory()->create();
        $salon = Business::create([
            'name' => 'Rose Glamour Salon',
            'slug' => 'rose-glamour',
            'type' => 'salon',
        ]);

        BusinessMember::create([
            'business_id' => $salon->id,
            'user_id' => $user->id,
            'role' => 'owner',
        ]);

        $token = $user->createToken('test')->plainTextToken;

        $response = $this->withHeader('Authorization', "Bearer {$token}")
            ->withHeader('X-Business-Id', $salon->id)
            ->getJson('/api/v1/restaurant/menu');

        $response->assertStatus(403)
            ->assertJsonPath('error.code', 'CAPABILITY_UNSUPPORTED');
    }

    public function test_restaurant_workspace_can_access_restaurant_menu(): void
    {
        $user = User::factory()->create();
        $restaurant = Business::create([
            'name' => 'Karachi Bites',
            'slug' => 'karachi-bites',
            'type' => 'restaurant',
        ]);

        BusinessMember::create([
            'business_id' => $restaurant->id,
            'user_id' => $user->id,
            'role' => 'owner',
        ]);

        MenuCategory::create([
            'business_id' => $restaurant->id,
            'name' => 'Fast Food',
            'sort_order' => 1,
            'is_active' => true,
        ]);

        $token = $user->createToken('test')->plainTextToken;

        $response = $this->withHeader('Authorization', "Bearer {$token}")
            ->withHeader('X-Business-Id', $restaurant->id)
            ->getJson('/api/v1/restaurant/menu');

        $response->assertStatus(200)
            ->assertJsonPath('data.0.name', 'Fast Food');
    }
}
