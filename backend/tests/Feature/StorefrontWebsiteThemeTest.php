<?php

namespace Tests\Feature;

use App\Models\Business;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class StorefrontWebsiteThemeTest extends TestCase
{
    use RefreshDatabase;

    private function menu(array $metadata = []): \Illuminate\Testing\TestResponse
    {
        Business::create([
            'name' => 'Burger Bar', 'slug' => 'burger-bar', 'type' => 'restaurant', 'currency' => 'PKR',
            'is_active' => true, 'metadata' => $metadata,
        ]);

        return $this->getJson('/api/v1/storefront/burger-bar/menu')->assertOk();
    }

    public function test_menu_has_defaults_when_no_settings(): void
    {
        $this->menu()
            ->assertJsonPath('data.theme', ['accent' => '#15803d', 'headingFont' => 'poppins', 'bodyFont' => 'dm-sans'])
            ->assertJsonPath('data.banners', [])
            ->assertJsonPath('data.announcement', null);
    }

    public function test_menu_banners_fall_back_to_banner_url(): void
    {
        $this->menu(['banner_url' => 'https://cdn.example.com/cover.jpg'])
            ->assertJsonPath('data.banners', ['https://cdn.example.com/cover.jpg']);
    }

    public function test_menu_banners_custom_replace_banner_url(): void
    {
        $id = (string) \Illuminate\Support\Str::uuid();
        $response = $this->menu([
            'banner_url' => 'https://cdn.example.com/cover.jpg',
            'website' => ['banners' => [['id' => $id]]],
        ]);

        $banners = $response->json('data.banners');
        $this->assertCount(1, $banners);
        $this->assertStringContainsString('/api/v1/media/website-banners/', $banners[0]);
        $this->assertStringContainsString($id, $banners[0]);
    }

    public function test_menu_announcement_only_when_enabled_and_not_empty(): void
    {
        $this->menu(['website' => ['announcement' => ['enabled' => true, 'text' => 'Free delivery']]])
            ->assertJsonPath('data.announcement', ['text' => 'Free delivery']);
    }

    public function test_menu_announcement_hidden_when_disabled(): void
    {
        $this->menu(['website' => ['announcement' => ['enabled' => false, 'text' => 'Free delivery']]])
            ->assertJsonPath('data.announcement', null);
    }

    public function test_menu_survives_malformed_website_metadata(): void
    {
        $this->menu(['website' => 'garbage'])
            ->assertJsonPath('data.theme.accent', '#15803d')
            ->assertJsonPath('data.banners', []);
    }

    public function test_existing_menu_fields_unchanged(): void
    {
        $this->menu(['banner_url' => 'https://cdn.example.com/cover.jpg'])
            ->assertJsonPath('data.restaurant.heroImageUrl', 'https://cdn.example.com/cover.jpg')
            ->assertJsonPath('data.restaurant.name', 'Burger Bar')
            ->assertJsonStructure(['data' => ['restaurant', 'categories', 'products', 'deals']]);
    }
}
