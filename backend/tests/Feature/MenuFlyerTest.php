<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\BusinessMember;
use App\Models\MenuFlyer;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class MenuFlyerTest extends TestCase
{
    use RefreshDatabase;

    protected User $user;
    protected Business $business;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');

        $this->user = User::factory()->create();
        $this->business = Business::create([
            'name' => 'Test Restaurant',
            'slug' => 'test-restaurant-' . uniqid(),
            'type' => 'restaurant',
        ]);

        BusinessMember::create([
            'business_id' => $this->business->id,
            'user_id' => $this->user->id,
            'role' => 'owner',
        ]);
    }

    public function test_can_upload_menu_flyer()
    {
        $file = UploadedFile::fake()->create('menu_flyer.jpg', 500, 'image/jpeg');

        $response = $this->actingAs($this->user)
            ->withHeader('X-Business-Id', $this->business->id)
            ->postJson('/api/v1/restaurant/menu-flyers', [
                'file' => $file,
            ]);

        $response->assertStatus(201)
            ->assertJsonPath('data.original_name', 'menu_flyer.jpg');

        $flyer = MenuFlyer::first();
        $this->assertNotNull($flyer);
        $this->assertEquals('menu_flyer.jpg', $flyer->original_name);

        // Assert physical file exists on disk
        Storage::disk('public')->assertExists($flyer->file_path);
    }

    public function test_deleting_menu_flyer_removes_record_and_physical_file()
    {
        $file = UploadedFile::fake()->create('menu_to_delete.png', 300, 'image/png');

        $uploadResponse = $this->actingAs($this->user)
            ->withHeader('X-Business-Id', $this->business->id)
            ->postJson('/api/v1/restaurant/menu-flyers', [
                'file' => $file,
            ]);

        $flyerId = $uploadResponse->json('data.id');
        $filePath = MenuFlyer::find($flyerId)->file_path;

        Storage::disk('public')->assertExists($filePath);

        // Now delete
        $deleteResponse = $this->actingAs($this->user)
            ->withHeader('X-Business-Id', $this->business->id)
            ->deleteJson("/api/v1/restaurant/menu-flyers/{$flyerId}");

        $deleteResponse->assertStatus(200);

        // Verify record is gone from database
        $this->assertDatabaseMissing('menu_flyers', ['id' => $flyerId]);

        // Verify physical file is gone from storage disk
        Storage::disk('public')->assertMissing($filePath);
    }

    public function test_rejects_files_over_2mb()
    {
        // 2.5 MB file (2560 KB)
        $file = UploadedFile::fake()->create('large_flyer.pdf', 2560, 'application/pdf');

        $response = $this->actingAs($this->user)
            ->withHeader('X-Business-Id', $this->business->id)
            ->postJson('/api/v1/restaurant/menu-flyers', [
                'file' => $file,
            ]);

        $response->assertStatus(422);
    }

    public function test_enforces_max_5_files_limit()
    {
        for ($i = 1; $i <= 5; $i++) {
            MenuFlyer::create([
                'business_id' => $this->business->id,
                'original_name' => "flyer_{$i}.jpg",
                'file_path' => "menu-flyers/flyer_{$i}.jpg",
                'file_url' => "http://localhost/storage/menu-flyers/flyer_{$i}.jpg",
                'file_size' => 1000,
                'mime_type' => 'image/jpeg',
                'extension' => 'jpg',
                'status' => 'ready',
            ]);
        }

        $file = UploadedFile::fake()->create('6th_flyer.jpg', 500, 'image/jpeg');

        $response = $this->actingAs($this->user)
            ->withHeader('X-Business-Id', $this->business->id)
            ->postJson('/api/v1/restaurant/menu-flyers', [
                'file' => $file,
            ]);

        $response->assertStatus(422)
            ->assertJsonPath('error.code', 'LIMIT_EXCEEDED');
    }
}
