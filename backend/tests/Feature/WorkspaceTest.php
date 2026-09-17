<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\BusinessMember;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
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

    public function test_can_upload_business_logo(): void
    {
        \Illuminate\Support\Facades\Storage::fake('public');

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
        $file = \Illuminate\Http\UploadedFile::fake()->create('store_logo.png', 100, 'image/png');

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
