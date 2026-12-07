<?php

namespace Tests\Feature;

use App\Models\Business;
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
}
