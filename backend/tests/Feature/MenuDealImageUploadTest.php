<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\BusinessMember;
use App\Models\MenuCategory;
use App\Models\MenuDeal;
use App\Models\MenuItem;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * A deal can have a picture that the owner uploads, and it shows on the web menu (like a dish picture).
 */
class MenuDealImageUploadTest extends TestCase
{
    use RefreshDatabase;

    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==';

    private Business $business;

    private string $token;

    private MenuDeal $deal;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        Storage::fake('public');
        $user = User::factory()->create();
        $this->business = Business::create(['name' => 'Burger Lab', 'slug' => 'burger-lab', 'type' => 'restaurant', 'is_active' => true, 'plan' => 'Business', 'ai_enabled' => true]);
        BusinessMember::create(['business_id' => $this->business->id, 'user_id' => $user->id, 'role' => 'owner']);
        $this->token = $user->createToken('test')->plainTextToken;
        MenuCategory::create(['business_id' => $this->business->id, 'name' => 'Burgers', 'sort_order' => 1, 'is_active' => true]);
        $this->deal = MenuDeal::create(['business_id' => $this->business->id, 'group_name' => 'Special Deals', 'name' => 'Family Combo', 'price' => 1500, 'is_available' => true]);
    }

    private function png(string $name = 'deal.png'): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'png');
        file_put_contents($path, base64_decode(self::PNG));

        return new UploadedFile($path, $name, 'image/png', null, true);
    }

    private function api(?string $token = null)
    {
        return $this->withHeader('Authorization', 'Bearer '.($token ?? $this->token))->withHeader('X-Business-Id', $this->business->id);
    }

    private function upload(?MenuDeal $deal = null, ?UploadedFile $file = null)
    {
        return $this->api()->post('/api/v1/restaurant/menu/deals/'.($deal ?? $this->deal)->id.'/image', ['image' => $file ?? $this->png()], ['Accept' => 'application/json']);
    }

    private function webDeal(): ?array
    {
        $web = $this->getJson('/api/v1/storefront/burger-lab/menu')->assertOk();

        return collect($web->json('data.deals'))->firstWhere('title', 'Family Combo');
    }

    public function test_an_uploaded_picture_is_stored_and_served_from_one_stable_address(): void
    {
        $response = $this->upload()->assertOk();

        $this->assertStringContainsString('/api/v1/media/menu-deals/'.$this->deal->id.'?v=', $response->json('data.image_url'));
        $path = $this->deal->fresh()->image_path;
        Storage::disk('public')->assertExists($path);
        $this->assertStringStartsWith('menu-deals/'.$this->business->id.'/', $path);

        $served = $this->get('/api/v1/media/menu-deals/'.$this->deal->id);
        $served->assertOk();
        $this->assertStringContainsString('immutable', (string) $served->headers->get('Cache-Control'));
        $this->assertStringContainsString('image/png', (string) $served->headers->get('Content-Type'));
    }

    public function test_the_picture_reaches_the_dashboard_and_the_web_menu_even_after_the_menu_was_cached(): void
    {
        $this->assertNull($this->webDeal()['imageUrl']);

        $this->upload()->assertOk();
        $expected = $this->deal->fresh()->image_url;

        $dashboard = collect($this->api()->getJson('/api/v1/restaurant/menu/deals')->assertOk()->json('data'))->firstWhere('name', 'Family Combo');
        $this->assertSame($expected, $dashboard['image_url']);
        $this->assertSame($expected, $this->webDeal()['imageUrl']);

        $this->api()->deleteJson('/api/v1/restaurant/menu/deals/'.$this->deal->id.'/image')->assertOk();
        $this->assertNull($this->webDeal()['imageUrl']);
    }

    public function test_a_deal_without_a_picture_has_no_address(): void
    {
        $this->assertNull($this->deal->fresh()->image_url);
        $this->get('/api/v1/media/menu-deals/'.$this->deal->id)->assertNotFound();
        $this->get('/api/v1/media/menu-deals/00000000-0000-0000-0000-000000000000')->assertNotFound();
    }

    public function test_uploading_again_replaces_the_picture_and_deletes_the_old_file(): void
    {
        $this->upload()->assertOk();
        $first = $this->deal->fresh()->image_path;

        $this->upload(null, $this->png('second.png'))->assertOk();

        $second = $this->deal->fresh()->image_path;
        $this->assertNotSame($first, $second);
        Storage::disk('public')->assertMissing($first);
        Storage::disk('public')->assertExists($second);
    }

    public function test_removing_the_picture_deletes_the_file_and_the_address(): void
    {
        $this->upload()->assertOk();
        $path = $this->deal->fresh()->image_path;

        $this->api()->deleteJson('/api/v1/restaurant/menu/deals/'.$this->deal->id.'/image')->assertOk()->assertJsonPath('data.image_url', null);

        Storage::disk('public')->assertMissing($path);
        $this->get('/api/v1/media/menu-deals/'.$this->deal->id)->assertNotFound();
    }

    public function test_only_pictures_are_accepted(): void
    {
        $this->upload(null, UploadedFile::fake()->createWithContent('notes.png', 'this is not a picture'))->assertStatus(422);
        $this->upload(null, UploadedFile::fake()->createWithContent('menu.pdf', "%PDF-1.4\n%fake"))->assertStatus(422);
        $this->upload(null, UploadedFile::fake()->create('huge.png', 6000, 'image/png'))->assertStatus(422);

        $this->assertNull($this->deal->fresh()->image_path);
    }

    public function test_another_restaurant_cannot_change_my_deal_picture(): void
    {
        $other = User::factory()->create();
        $otherBusiness = Business::create(['name' => 'Other', 'slug' => 'other', 'type' => 'restaurant', 'is_active' => true, 'plan' => 'Business', 'ai_enabled' => true]);
        BusinessMember::create(['business_id' => $otherBusiness->id, 'user_id' => $other->id, 'role' => 'owner']);
        $headers = ['Authorization' => 'Bearer '.$other->createToken('t')->plainTextToken, 'X-Business-Id' => $otherBusiness->id];

        $this->withHeaders($headers)->post('/api/v1/restaurant/menu/deals/'.$this->deal->id.'/image', ['image' => $this->png()], ['Accept' => 'application/json'])->assertStatus(404);
        $this->withHeaders($headers)->deleteJson('/api/v1/restaurant/menu/deals/'.$this->deal->id.'/image')->assertStatus(404);

        $this->assertNull($this->deal->fresh()->image_path);
    }

    public function test_a_login_is_needed_to_upload(): void
    {
        $this->post('/api/v1/restaurant/menu/deals/'.$this->deal->id.'/image', ['image' => $this->png()], ['Accept' => 'application/json'])->assertStatus(401);
    }

    public function test_deleting_deals_deletes_their_pictures(): void
    {
        $second = MenuDeal::create(['business_id' => $this->business->id, 'group_name' => 'Special Deals', 'name' => 'Lunch Box', 'price' => 600, 'is_available' => true]);
        $third = MenuDeal::create(['business_id' => $this->business->id, 'group_name' => 'Dream Deals', 'name' => 'Dream', 'price' => 900, 'is_available' => true]);
        $this->upload()->assertOk();
        $this->upload($second)->assertOk();
        $this->upload($third)->assertOk();
        $firstPath = $this->deal->fresh()->image_path;
        $secondPath = $second->fresh()->image_path;
        $thirdPath = $third->fresh()->image_path;

        $this->api()->deleteJson('/api/v1/restaurant/menu/deals/'.$this->deal->id)->assertOk();
        Storage::disk('public')->assertMissing($firstPath);

        $this->api()->postJson('/api/v1/restaurant/menu/deals/bulk-delete', ['ids' => [$second->id]])->assertOk();
        Storage::disk('public')->assertMissing($secondPath);

        $this->api()->postJson('/api/v1/restaurant/menu/deals/groups/delete', ['group_name' => 'Dream Deals', 'delete_deals' => true])->assertOk();
        Storage::disk('public')->assertMissing($thirdPath);
    }
}
