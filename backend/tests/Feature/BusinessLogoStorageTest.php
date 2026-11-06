<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\BusinessMember;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * The business logo is kept in our storage and served from one stable public address, so it shows in the dashboard,
 * on the web menu and as the browser tab icon (a link to the server's own disk broke on every deploy).
 */
class BusinessLogoStorageTest extends TestCase
{
    use RefreshDatabase;

    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==';

    private Business $business;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        Storage::fake('public');
        $user = User::factory()->create();
        $this->business = Business::create(['name' => 'Turkish Hub', 'slug' => 'turkish-hub', 'type' => 'restaurant', 'is_active' => true, 'plan' => 'Business', 'ai_enabled' => true]);
        BusinessMember::create(['business_id' => $this->business->id, 'user_id' => $user->id, 'role' => 'owner']);
        $this->token = $user->createToken('test')->plainTextToken;
    }

    private function png(string $name = 'logo.png'): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'png');
        file_put_contents($path, base64_decode(self::PNG));

        return new UploadedFile($path, $name, 'image/png', null, true);
    }

    private function api()
    {
        return $this->withHeader('Authorization', 'Bearer '.$this->token)->withHeader('X-Business-Id', $this->business->id);
    }

    private function upload(?UploadedFile $file = null)
    {
        return $this->api()->post('/api/v1/workspace/logo', ['logo' => $file ?? $this->png()], ['Accept' => 'application/json']);
    }

    public function test_an_uploaded_logo_is_stored_in_our_storage_and_served_from_one_stable_address(): void
    {
        $response = $this->upload()->assertOk();

        $url = $response->json('data.logo_url');
        $this->assertStringContainsString('/api/v1/media/business-logos/'.$this->business->id.'?v=', $url);
        $this->assertStringNotContainsString('/storage/', $url, 'No more link to the server disk.');
        $path = $this->business->fresh()->metadata['logo_path'];
        Storage::disk('public')->assertExists($path);
        $this->assertStringStartsWith('business-logos/'.$this->business->id.'/', $path);

        $served = $this->get('/api/v1/media/business-logos/'.$this->business->id);
        $served->assertOk();
        $this->assertStringContainsString('immutable', (string) $served->headers->get('Cache-Control'));
        $this->assertStringContainsString('image/png', (string) $served->headers->get('Content-Type'));
        $this->assertSame('nosniff', $served->headers->get('X-Content-Type-Options'));
        $this->assertStringContainsString('sandbox', (string) $served->headers->get('Content-Security-Policy'));
    }

    public function test_the_logo_reaches_the_dashboard_and_the_web_menu(): void
    {
        $this->assertNull($this->getJson('/api/v1/storefront/turkish-hub/menu')->assertOk()->json('data.restaurant.imageUrl'));

        $url = $this->upload()->assertOk()->json('data.logo_url');

        $this->assertSame($url, $this->api()->getJson('/api/v1/workspace')->assertOk()->json('data.logo_url'));
        $this->assertSame($url, $this->getJson('/api/v1/storefront/turkish-hub/menu')->assertOk()->json('data.restaurant.imageUrl'));
    }

    public function test_uploading_again_replaces_the_logo_and_deletes_the_old_file(): void
    {
        $this->upload()->assertOk();
        $first = $this->business->fresh()->metadata['logo_path'];

        $this->upload($this->png('second.png'))->assertOk();

        $second = $this->business->fresh()->metadata['logo_path'];
        $this->assertNotSame($first, $second);
        Storage::disk('public')->assertMissing($first);
        Storage::disk('public')->assertExists($second);
    }

    public function test_removing_the_logo_deletes_the_file_and_the_address(): void
    {
        $this->upload()->assertOk();
        $path = $this->business->fresh()->metadata['logo_path'];

        $this->api()->patchJson('/api/v1/workspace', ['logo_url' => null])->assertOk();

        Storage::disk('public')->assertMissing($path);
        $metadata = $this->business->fresh()->metadata;
        $this->assertEmpty($metadata['logo_url'] ?? null);
        $this->assertArrayNotHasKey('logo_path', $metadata);
        $this->get('/api/v1/media/business-logos/'.$this->business->id)->assertNotFound();
    }

    public function test_a_business_without_a_logo_or_an_unknown_business_is_a_404(): void
    {
        $this->get('/api/v1/media/business-logos/'.$this->business->id)->assertNotFound();
        $this->get('/api/v1/media/business-logos/00000000-0000-0000-0000-000000000000')->assertNotFound();
    }

    public function test_a_login_is_needed_to_upload(): void
    {
        $this->post('/api/v1/workspace/logo', ['logo' => $this->png()], ['Accept' => 'application/json'])->assertStatus(401);
    }
}
