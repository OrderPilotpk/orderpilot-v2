<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\BusinessMember;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class WorkspaceTest extends TestCase
{
    use RefreshDatabase;

    public function test_can_retrieve_workspace_details(): void
    {
        $user = User::factory()->create();
        $business = Business::create([
            'name' => 'Pizza Junction',
            'slug' => 'pizza-junction',
            'type' => 'restaurant',
            'phone' => '+923001234567',
            'currency' => 'PKR',
            'timezone' => 'Asia/Karachi',
        ]);

        BusinessMember::create([
            'business_id' => $business->id,
            'user_id' => $user->id,
            'role' => 'owner',
        ]);

        $token = $user->createToken('test')->plainTextToken;

        $response = $this->withHeader('Authorization', "Bearer {$token}")
            ->withHeader('X-Business-Id', $business->id)
            ->getJson('/api/v1/workspace');

        $response->assertStatus(200)
            ->assertJsonPath('data.name', 'Pizza Junction')
            ->assertJsonPath('data.vertical', 'restaurant')
            ->assertJsonPath('data.role', 'owner')
            ->assertJsonPath('data.currency', 'PKR');

        $this->assertContains('menu', $response->json('data.capabilities'));
        $this->assertContains('orders', $response->json('data.capabilities'));
    }

    public function test_can_update_workspace_details(): void
    {
        $user = User::factory()->create();
        $business = Business::create([
            'name' => 'Old Junction',
            'slug' => 'old-junction',
            'type' => 'restaurant',
            'currency' => 'PKR',
        ]);

        BusinessMember::create([
            'business_id' => $business->id,
            'user_id' => $user->id,
            'role' => 'owner',
        ]);

        $token = $user->createToken('test')->plainTextToken;

        $response = $this->withHeader('Authorization', "Bearer {$token}")
            ->withHeader('X-Business-Id', $business->id)
            ->patchJson('/api/v1/workspace', [
                'name' => 'New Junction',
                'currency' => 'USD',
            ]);

        $response->assertStatus(200)
            ->assertJsonPath('data.name', 'New Junction')
            ->assertJsonPath('data.currency', 'USD');

        $this->assertDatabaseHas('businesses', [
            'id' => $business->id,
            'name' => 'New Junction',
            'currency' => 'USD',
        ]);
    }

    public function test_delivery_zone_updates_have_stable_ids_and_do_not_duplicate_or_delete_all(): void
    {
        $user = User::factory()->create();
        $business = Business::create([
            'name' => 'Zone Test Restaurant',
            'slug' => 'zone-test-restaurant',
            'type' => 'restaurant',
        ]);
        BusinessMember::create([
            'business_id' => $business->id,
            'user_id' => $user->id,
            'role' => 'owner',
        ]);
        $token = $user->createToken('test')->plainTextToken;
        $headers = [
            'Authorization' => "Bearer {$token}",
            'X-Business-Id' => $business->id,
        ];

        $initial = $this->withHeaders($headers)->patchJson('/api/v1/workspace', [
            'delivery_zones' => [
                ['name' => 'Area A', 'keywords' => ['area a'], 'fee' => 100, 'min_order' => 500],
                ['name' => 'Area B', 'keywords' => ['area b'], 'fee' => 150, 'min_order' => 700],
            ],
        ])->assertOk();

        $zones = $initial->json('data.delivery_zones');
        $this->assertCount(2, $zones);
        $this->assertNotEmpty($zones[0]['id']);
        $this->assertNotEmpty($zones[1]['id']);

        $edited = $this->withHeaders($headers)->patchJson('/api/v1/workspace', [
            'delivery_zones' => [
                ['id' => $zones[0]['id'], 'name' => 'Area A Updated', 'keywords' => ['area a'], 'fee' => 125, 'min_order' => 500],
                $zones[1],
            ],
        ])->assertOk();
        $editedZones = $edited->json('data.delivery_zones');
        $this->assertCount(2, $editedZones);
        $this->assertSame('Area A Updated', $editedZones[0]['name']);
        $this->assertSame($zones[0]['id'], $editedZones[0]['id']);

        $deleted = $this->withHeaders($headers)->patchJson('/api/v1/workspace', [
            'delivery_zones' => [$editedZones[1]],
        ])->assertOk();
        $remaining = $deleted->json('data.delivery_zones');
        $this->assertCount(1, $remaining);
        $this->assertSame($zones[1]['id'], $remaining[0]['id']);
    }

    public function test_can_upload_business_logo(): void
    {
        Storage::fake('public');

        $user = User::factory()->create();
        $business = Business::create([
            'name' => 'Logo Burger',
            'slug' => 'logo-burger',
            'type' => 'restaurant',
            'currency' => 'PKR',
        ]);

        BusinessMember::create([
            'business_id' => $business->id,
            'user_id' => $user->id,
            'role' => 'owner',
        ]);

        $token = $user->createToken('test')->plainTextToken;
        $file = UploadedFile::fake()->create('store_logo.png', 100, 'image/png');

        $response = $this->withHeader('Authorization', "Bearer {$token}")
            ->withHeader('X-Business-Id', $business->id)
            ->postJson('/api/v1/workspace/logo', [
                'logo' => $file,
            ]);

        $response->assertStatus(200)
            ->assertJsonPath('data.workspace.name', 'Logo Burger')
            ->assertJsonStructure([
                'data' => [
                    'logo_url',
                    'workspace' => [
                        'id',
                        'logo_url',
                    ],
                ],
            ]);

        $this->assertNotNull($response->json('data.logo_url'));
        $this->assertStringContainsString('business-logos/logo_', $response->json('data.logo_url'));
    }
}
