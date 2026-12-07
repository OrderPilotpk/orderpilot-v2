<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Services\WebsiteBannerService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class WebsiteBannerTest extends TestCase
{
    use RefreshDatabase;

    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==';

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
    }

    private function business(string $slug = 'turkish-hub', array $metadata = []): Business
    {
        return Business::create(['name' => 'Hub '.$slug, 'slug' => $slug, 'type' => 'restaurant', 'is_active' => true, 'plan' => 'Business', 'ai_enabled' => true, 'metadata' => $metadata]);
    }

    private function png(): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'png');
        file_put_contents($path, base64_decode(self::PNG));

        return new UploadedFile($path, 'banner.png', 'image/png', null, true);
    }

    private function service(): WebsiteBannerService
    {
        return app(WebsiteBannerService::class);
    }

    public function test_store_returns_id_and_servable_url(): void
    {
        $business = $this->business();
        $banner = $this->service()->store($business, $this->png());

        $this->assertMatchesRegularExpression('/^[0-9a-f-]{36}$/', $banner['id']);
        $this->assertStringContainsString('/api/v1/media/website-banners/'.$business->id.'/'.$banner['id'], $banner['url']);
        $this->assertTrue($this->service()->exists($business, $banner['id']));

        $served = $this->get('/api/v1/media/website-banners/'.$business->id.'/'.$banner['id']);
        $served->assertOk();
        $this->assertStringContainsString('immutable', (string) $served->headers->get('Cache-Control'));
    }

    public function test_store_refuses_a_picture_larger_than_the_pixel_limit_before_decoding_it(): void
    {
        $business = $this->business();
        // A valid PNG header that declares 7000 x 7000 pixels: tiny on disk, huge once decoded.
        $png = base64_decode(self::PNG);
        $png = substr($png, 0, 16).pack('N', 7000).pack('N', 7000).substr($png, 24);
        $path = tempnam(sys_get_temp_dir(), 'png');
        file_put_contents($path, $png);

        $this->expectException(\Illuminate\Validation\ValidationException::class);
        $this->service()->store($business, new UploadedFile($path, 'big.png', 'image/png', null, true));
    }

    public function test_delete_removes_file(): void
    {
        $business = $this->business();
        $banner = $this->service()->store($business, $this->png());

        $this->service()->delete($business, $banner['id']);

        $this->assertFalse($this->service()->exists($business, $banner['id']));
    }

    public function test_purge_removes_only_unreferenced_files_older_than_24h(): void
    {
        $business = $this->business();
        $keptOld = $this->service()->store($business, $this->png());
        $freshUnreferenced = $this->service()->store($business, $this->png());
        $abandonedOld = $this->service()->store($business, $this->png());
        $business->forceFill(['metadata' => ['website' => ['banners' => [['id' => $keptOld['id']]]]]])->save();

        foreach ([$keptOld, $abandonedOld] as $banner) {
            touch(Storage::disk('public')->path($this->service()->pathFor($business, $banner['id'])), now()->subDays(2)->getTimestamp());
        }

        $removed = $this->service()->purgeAbandoned(now()->subDay());

        $this->assertSame(1, $removed);
        $this->assertTrue($this->service()->exists($business, $keptOld['id']));
        $this->assertTrue($this->service()->exists($business, $freshUnreferenced['id']));
        $this->assertFalse($this->service()->exists($business, $abandonedOld['id']));
    }

    public function test_response_404_for_unknown_id_and_for_other_business(): void
    {
        $a = $this->business('a-hub');
        $b = $this->business('b-hub');
        $banner = $this->service()->store($a, $this->png());

        $this->get('/api/v1/media/website-banners/'.$a->id.'/'.\Illuminate\Support\Str::uuid())->assertNotFound();
        $this->get('/api/v1/media/website-banners/'.$b->id.'/'.$banner['id'])->assertNotFound();
        $this->get('/api/v1/media/website-banners/'.$a->id.'/..%2F..%2Fx')->assertNotFound();
    }

    public function test_exif_orientation_maps_to_the_turn_a_photo_needs(): void
    {
        $this->assertSame([0, null], WebsiteBannerService::orientationSteps(1));
        $this->assertSame([180, null], WebsiteBannerService::orientationSteps(3));
        $this->assertSame([-90, null], WebsiteBannerService::orientationSteps(6));
        $this->assertSame([90, null], WebsiteBannerService::orientationSteps(8));
        $this->assertSame([0, 'h'], WebsiteBannerService::orientationSteps(2));
        $this->assertSame([0, null], WebsiteBannerService::orientationSteps(99));
    }
}
