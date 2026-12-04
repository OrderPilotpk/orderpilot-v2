<?php

namespace Tests\Feature;

use App\Models\Business;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/** The public menu may be reused by a browser for a few seconds, but an error answer must never be kept. */
class StorefrontMenuHttpCacheTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_found_menu_can_be_reused_by_the_browser_for_a_few_seconds(): void
    {
        Cache::flush();
        $business = Business::create(['name' => 'Cache Header', 'slug' => 'cache-header', 'type' => 'restaurant', 'is_active' => true, 'plan' => 'Business', 'ai_enabled' => true]);

        $response = $this->getJson('/api/v1/storefront/'.$business->slug.'/menu')->assertOk();

        $cacheControl = (string) $response->headers->get('Cache-Control');
        $this->assertStringContainsString('public', $cacheControl);
        $this->assertStringContainsString('max-age=15', $cacheControl);
    }

    public function test_an_unknown_restaurant_is_never_kept_by_a_browser(): void
    {
        $response = $this->getJson('/api/v1/storefront/no-such-restaurant-zz/menu')->assertNotFound();

        $this->assertStringNotContainsString('max-age=15', (string) $response->headers->get('Cache-Control'));
    }
}
