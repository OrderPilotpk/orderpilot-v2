<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\BusinessMember;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use App\Services\WebsiteSettingsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class WebsiteSettingsTest extends TestCase
{
    use RefreshDatabase;

    private function business(array $metadata = []): Business
    {
        return Business::create([
            'name' => 'Turkish Hub', 'slug' => 'turkish-hub', 'type' => 'restaurant', 'is_active' => true,
            'plan' => 'Business', 'ai_enabled' => true, 'metadata' => $metadata,
        ]);
    }

    private function valid(array $override = []): array
    {
        return array_replace([
            'accent' => '#6b21a8',
            'headingFont' => 'playfair-display',
            'bodyFont' => 'inter',
            'banners' => [],
            'announcement' => ['enabled' => true, 'text' => 'Free delivery over Rs. 1,500'],
        ], $override);
    }

    public function test_defaults_when_metadata_empty(): void
    {
        $settings = app(WebsiteSettingsService::class)->get($this->business());

        $this->assertSame('#15803d', $settings['accent']);
        $this->assertSame('poppins', $settings['headingFont']);
        $this->assertSame('dm-sans', $settings['bodyFont']);
        $this->assertSame([], $settings['banners']);
        $this->assertSame(['enabled' => false, 'text' => ''], $settings['announcement']);
    }

    public function test_malformed_metadata_falls_back_per_field(): void
    {
        $business = $this->business(['website' => [
            'accent' => 'purple',
            'headingFont' => 'comic-sans',
            'bodyFont' => 'inter',
            'banners' => array_map(fn ($i) => ['id' => "b$i"], range(1, 7)),
            'announcement' => ['enabled' => 'yes', 'text' => ['x']],
        ]]);

        $settings = app(WebsiteSettingsService::class)->get($business);

        $this->assertSame('#15803d', $settings['accent']);
        $this->assertSame('poppins', $settings['headingFont']);
        $this->assertSame('inter', $settings['bodyFont']);
        $this->assertCount(5, $settings['banners']);
        $this->assertSame(['enabled' => false, 'text' => ''], $settings['announcement']);
    }

    public function test_validate_rejects_bad_accent(): void
    {
        $this->expectException(ValidationException::class);
        app(WebsiteSettingsService::class)->validate($this->valid(['accent' => 'red']));
    }

    public function test_validate_rejects_unknown_font(): void
    {
        $this->expectException(ValidationException::class);
        app(WebsiteSettingsService::class)->validate($this->valid(['bodyFont' => 'papyrus']));
    }

    public function test_validate_rejects_six_banners(): void
    {
        $this->expectException(ValidationException::class);
        app(WebsiteSettingsService::class)->validate($this->valid(['banners' => ['a', 'b', 'c', 'd', 'e', 'f']]));
    }

    public function test_validate_rejects_long_announcement(): void
    {
        $this->expectException(ValidationException::class);
        app(WebsiteSettingsService::class)->validate($this->valid(['announcement' => ['enabled' => true, 'text' => str_repeat('a', 121)]]));
    }

    public function test_validate_accepts_same_font_for_heading_and_body(): void
    {
        $clean = app(WebsiteSettingsService::class)->validate($this->valid(['headingFont' => 'lora', 'bodyFont' => 'lora']));

        $this->assertSame('lora', $clean['headingFont']);
        $this->assertSame('lora', $clean['bodyFont']);
    }

    // ---- HTTP (dashboard) ----

    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==';

    private function as(string $role, Business $business)
    {
        $user = User::factory()->create();
        BusinessMember::create(['business_id' => $business->id, 'user_id' => $user->id, 'role' => $role, 'is_active' => true]);

        return $this->actingAs($user)->withHeader('X-Business-Id', $business->id);
    }

    private function png(string $name = 'banner.png'): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'png');
        file_put_contents($path, base64_decode(self::PNG));

        return new UploadedFile($path, $name, 'image/png', null, true);
    }

    private function uploadBanner(Business $business): array
    {
        return $this->as('owner', $business)->post('/api/v1/website-settings/banners', ['banner' => $this->png()], ['Accept' => 'application/json'])
            ->assertOk()->json('data');
    }

    public function test_put_saves_and_get_returns_settings(): void
    {
        Storage::fake('public');
        $business = $this->business();
        $banner = $this->uploadBanner($business);

        $this->as('owner', $business)->putJson('/api/v1/website-settings', $this->valid(['banners' => [$banner['id']]]))
            ->assertOk()->assertJsonPath('data.settings.accent', '#6b21a8')->assertJsonPath('data.settings.banners.0.id', $banner['id']);

        $this->as('manager', $business)->getJson('/api/v1/website-settings')
            ->assertOk()
            ->assertJsonPath('data.settings.headingFont', 'playfair-display')
            ->assertJsonPath('data.settings.announcement.text', 'Free delivery over Rs. 1,500')
            ->assertJsonPath('data.settings.banners.0.url', $banner['url'])
            ->assertJsonPath('data.defaults.accent', '#15803d')
            ->assertJsonStructure(['data' => ['storefrontUrl']]);
    }

    public function test_put_with_other_business_banner_id_is_422_and_saves_nothing(): void
    {
        Storage::fake('public');
        $mine = $this->business();
        $other = Business::create(['name' => 'Other', 'slug' => 'other-hub', 'type' => 'restaurant', 'is_active' => true, 'plan' => 'Business']);
        $foreign = $this->uploadBanner($other);

        $this->as('owner', $mine)->putJson('/api/v1/website-settings', $this->valid(['banners' => [$foreign['id']]]))->assertStatus(422);

        $this->assertArrayNotHasKey('website', $mine->fresh()->metadata ?? []);
    }

    public function test_operator_role_cannot_write_or_read(): void
    {
        $business = $this->business();

        $this->as('operator', $business)->putJson('/api/v1/website-settings', $this->valid())->assertForbidden();
        $this->as('operator', $business)->getJson('/api/v1/website-settings')->assertForbidden();
    }

    public function test_removed_banner_file_is_deleted_on_save(): void
    {
        Storage::fake('public');
        $business = $this->business();
        $a = $this->uploadBanner($business);
        $b = $this->uploadBanner($business);
        $this->as('owner', $business)->putJson('/api/v1/website-settings', $this->valid(['banners' => [$a['id'], $b['id']]]))->assertOk();

        $this->as('owner', $business)->putJson('/api/v1/website-settings', $this->valid(['banners' => [$b['id']]]))->assertOk();

        $service = app(\App\Services\WebsiteBannerService::class);
        $this->assertFalse($service->exists($business, $a['id']));
        $this->assertTrue($service->exists($business, $b['id']));
    }

    public function test_an_owner_with_five_saved_banners_can_upload_a_replacement(): void
    {
        Storage::fake('public');
        $business = $this->business(['website' => ['banners' => array_map(fn ($i) => ['id' => (string) \Illuminate\Support\Str::uuid()], range(1, 5))]]);

        $this->as('owner', $business)->post('/api/v1/website-settings/banners', ['banner' => $this->png()], ['Accept' => 'application/json'])->assertOk();
    }

    public function test_upload_is_refused_when_ten_files_are_already_stored(): void
    {
        Storage::fake('public');
        $business = $this->business();
        $banners = app(\App\Services\WebsiteBannerService::class);
        foreach (range(1, 10) as $i) {
            $banners->store($business, $this->png());
        }

        $this->as('owner', $business)->post('/api/v1/website-settings/banners', ['banner' => $this->png()], ['Accept' => 'application/json'])->assertStatus(422);
    }

    public function test_dashboard_payload_tells_the_preview_which_cover_the_storefront_falls_back_to(): void
    {
        $withCover = $this->business(['banner_url' => 'https://cdn.example.com/cover.jpg']);
        $this->as('owner', $withCover)->getJson('/api/v1/website-settings')->assertOk()->assertJsonPath('data.coverFallback', ['https://cdn.example.com/cover.jpg']);

        $without = Business::create(['name' => 'Plain', 'slug' => 'plain-hub', 'type' => 'restaurant', 'is_active' => true, 'plan' => 'Business']);
        $this->as('owner', $without)->getJson('/api/v1/website-settings')->assertOk()->assertJsonPath('data.coverFallback', []);
    }

    public function test_svg_upload_rejected(): void
    {
        Storage::fake('public');
        $business = $this->business();
        $path = tempnam(sys_get_temp_dir(), 'svg');
        file_put_contents($path, '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>');
        $svg = new UploadedFile($path, 'x.svg', 'image/svg+xml', null, true);

        $this->as('owner', $business)->post('/api/v1/website-settings/banners', ['banner' => $svg], ['Accept' => 'application/json'])->assertStatus(422);
    }

    public function test_delete_endpoint_removes_file_and_saved_reference(): void
    {
        Storage::fake('public');
        $business = $this->business();
        $a = $this->uploadBanner($business);
        $this->as('owner', $business)->putJson('/api/v1/website-settings', $this->valid(['banners' => [$a['id']]]))->assertOk();

        $this->as('owner', $business)->deleteJson('/api/v1/website-settings/banners/'.$a['id'])->assertNoContent();

        $this->assertFalse(app(\App\Services\WebsiteBannerService::class)->exists($business, $a['id']));
        $this->assertSame([], app(WebsiteSettingsService::class)->get($business->fresh())['banners']);
    }

    public function test_deleting_a_banner_that_is_not_yours_is_404_and_leaves_it_alone(): void
    {
        Storage::fake('public');
        $mine = $this->business();
        $other = Business::create(['name' => 'Other', 'slug' => 'other-hub', 'type' => 'restaurant', 'is_active' => true, 'plan' => 'Business']);
        $foreign = $this->uploadBanner($other);

        $this->as('owner', $mine)->deleteJson('/api/v1/website-settings/banners/'.$foreign['id'])->assertNotFound();
        $this->as('owner', $mine)->deleteJson('/api/v1/website-settings/banners/'.\Illuminate\Support\Str::uuid())->assertNotFound();

        $this->assertTrue(app(\App\Services\WebsiteBannerService::class)->exists($other, $foreign['id']));
    }
}
