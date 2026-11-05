<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\BusinessMember;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * A dish picture is uploaded (no more typing a link) and shows everywhere: dashboard, web menu, QR menu.
 */
class MenuItemImageUploadTest extends TestCase
{
    use RefreshDatabase;

    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==';

    private Business $business;

    private string $token;

    private MenuItem $item;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        Storage::fake('public');
        $user = User::factory()->create();
        $this->business = Business::create(['name' => 'Burger Lab', 'slug' => 'burger-lab', 'type' => 'restaurant', 'is_active' => true, 'plan' => 'Business', 'ai_enabled' => true]);
        BusinessMember::create(['business_id' => $this->business->id, 'user_id' => $user->id, 'role' => 'owner']);
        $this->token = $user->createToken('test')->plainTextToken;
        $category = MenuCategory::create(['business_id' => $this->business->id, 'name' => 'Burgers', 'sort_order' => 1, 'is_active' => true]);
        $this->item = MenuItem::create(['business_id' => $this->business->id, 'category_id' => $category->id, 'name' => 'Zinger Burger', 'price' => 550, 'is_available' => true, 'sort_order' => 1]);
    }

    private function png(string $name = 'dish.png'): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'png');
        file_put_contents($path, base64_decode(self::PNG));

        return new UploadedFile($path, $name, 'image/png', null, true);
    }

    private function api(?string $token = null)
    {
        return $this->withHeader('Authorization', 'Bearer '.($token ?? $this->token))->withHeader('X-Business-Id', $this->business->id);
    }

    private function upload(?MenuItem $item = null, ?UploadedFile $file = null, ?string $token = null)
    {
        return $this->api($token)->post('/api/v1/restaurant/menu/'.($item ?? $this->item)->id.'/image', ['image' => $file ?? $this->png()], ['Accept' => 'application/json']);
    }

    public function test_an_uploaded_picture_is_stored_and_served_from_one_stable_address(): void
    {
        $response = $this->upload()->assertOk();

        $url = $response->json('data.image_url');
        $this->assertStringContainsString('/api/v1/media/menu-items/'.$this->item->id.'?v=', $url);
        $path = $this->item->fresh()->image_path;
        Storage::disk('public')->assertExists($path);
        $this->assertStringStartsWith('menu-items/'.$this->business->id.'/', $path);

        $served = $this->get('/api/v1/media/menu-items/'.$this->item->id);
        $served->assertOk();
        $this->assertStringContainsString('immutable', (string) $served->headers->get('Cache-Control'));
        $this->assertStringContainsString('image/png', (string) $served->headers->get('Content-Type'));
    }

    public function test_the_picture_reaches_the_dashboard_and_the_web_menu(): void
    {
        $this->upload()->assertOk();
        $expected = $this->item->fresh()->image_url;

        $dashboard = $this->api()->getJson('/api/v1/restaurant/menu/'.$this->item->id)->assertOk();
        $this->assertSame($expected, $dashboard->json('data.image_url'));

        $web = $this->getJson('/api/v1/storefront/burger-lab/menu')->assertOk();
        $this->assertSame($expected, collect($web->json('data.products'))->firstWhere('name', 'Zinger Burger')['imageUrl']);
    }

    public function test_the_web_menu_shows_the_new_picture_even_after_it_was_cached(): void
    {
        $before = $this->getJson('/api/v1/storefront/burger-lab/menu')->assertOk();
        $this->assertNull(collect($before->json('data.products'))->firstWhere('name', 'Zinger Burger')['imageUrl']);

        $this->upload()->assertOk();

        $after = $this->getJson('/api/v1/storefront/burger-lab/menu')->assertOk();
        $this->assertStringContainsString('/api/v1/media/menu-items/', collect($after->json('data.products'))->firstWhere('name', 'Zinger Burger')['imageUrl']);

        $this->api()->deleteJson('/api/v1/restaurant/menu/'.$this->item->id.'/image')->assertOk();
        $gone = $this->getJson('/api/v1/storefront/burger-lab/menu')->assertOk();
        $this->assertNull(collect($gone->json('data.products'))->firstWhere('name', 'Zinger Burger')['imageUrl']);
    }

    public function test_uploading_again_replaces_the_picture_and_deletes_the_old_file(): void
    {
        $this->upload()->assertOk();
        $first = $this->item->fresh()->image_path;

        $this->upload(null, $this->png('second.png'))->assertOk();

        $second = $this->item->fresh()->image_path;
        $this->assertNotSame($first, $second);
        Storage::disk('public')->assertMissing($first);
        Storage::disk('public')->assertExists($second);
    }

    public function test_removing_the_picture_deletes_the_file_and_the_address(): void
    {
        $this->upload()->assertOk();
        $path = $this->item->fresh()->image_path;

        $this->api()->deleteJson('/api/v1/restaurant/menu/'.$this->item->id.'/image')->assertOk()->assertJsonPath('data.image_url', null);

        Storage::disk('public')->assertMissing($path);
        $this->get('/api/v1/media/menu-items/'.$this->item->id)->assertNotFound();
    }

    public function test_only_pictures_are_accepted(): void
    {
        $text = UploadedFile::fake()->createWithContent('notes.png', 'this is not a picture');
        $this->upload(null, $text)->assertStatus(422);

        $pdf = UploadedFile::fake()->createWithContent('menu.pdf', "%PDF-1.4\n%fake");
        $this->upload(null, $pdf)->assertStatus(422);

        $this->assertNull($this->item->fresh()->image_path);
    }

    public function test_a_picture_over_five_megabytes_is_refused(): void
    {
        $big = UploadedFile::fake()->create('huge.png', 6000, 'image/png');

        $this->upload(null, $big)->assertStatus(422);
    }

    public function test_another_restaurant_cannot_change_my_dish_picture(): void
    {
        $other = User::factory()->create();
        $otherBusiness = Business::create(['name' => 'Other', 'slug' => 'other', 'type' => 'restaurant', 'is_active' => true, 'plan' => 'Business', 'ai_enabled' => true]);
        BusinessMember::create(['business_id' => $otherBusiness->id, 'user_id' => $other->id, 'role' => 'owner']);
        $otherToken = $other->createToken('t')->plainTextToken;

        $this->withHeader('Authorization', 'Bearer '.$otherToken)->withHeader('X-Business-Id', $otherBusiness->id)
            ->post('/api/v1/restaurant/menu/'.$this->item->id.'/image', ['image' => $this->png()], ['Accept' => 'application/json'])
            ->assertStatus(404);

        $this->assertNull($this->item->fresh()->image_path);
    }

    public function test_a_login_is_needed_to_upload(): void
    {
        $this->post('/api/v1/restaurant/menu/'.$this->item->id.'/image', ['image' => $this->png()], ['Accept' => 'application/json'])->assertStatus(401);
    }

    public function test_a_link_can_no_longer_be_entered_but_an_old_link_keeps_showing(): void
    {
        MenuItem::whereKey($this->item->id)->update(['image_url' => 'https://example.com/old-photo.jpg']);

        $this->api()->patchJson('/api/v1/restaurant/menu/'.$this->item->id, ['image_url' => 'https://evil.example/new.jpg', 'name' => 'Zinger Burger Deluxe'])->assertOk();

        $this->assertSame('https://example.com/old-photo.jpg', $this->item->fresh()->image_url, 'The link in the request is ignored.');
        $created = $this->api()->postJson('/api/v1/restaurant/menu', ['category_id' => $this->item->category_id, 'name' => 'Fries', 'price' => 200, 'image_url' => 'https://evil.example/f.jpg'])->assertCreated();
        $this->assertNull($created->json('data.image_url'));

        $this->upload()->assertOk();
        $this->assertStringContainsString('/api/v1/media/menu-items/', $this->item->fresh()->image_url, 'Once a picture is uploaded it replaces the old link.');
        $this->api()->deleteJson('/api/v1/restaurant/menu/'.$this->item->id.'/image')->assertOk();
        $this->assertNull($this->item->fresh()->image_url, 'Remove means no picture at all, the old link included.');
    }

    public function test_remove_also_clears_an_old_link_when_nothing_was_uploaded(): void
    {
        MenuItem::whereKey($this->item->id)->update(['image_url' => 'https://example.com/old-photo.jpg']);

        $this->api()->deleteJson('/api/v1/restaurant/menu/'.$this->item->id.'/image')->assertOk()->assertJsonPath('data.image_url', null);

        $this->assertNull($this->item->fresh()->image_url);
    }

    public function test_deleting_dishes_deletes_their_pictures(): void
    {
        $second = MenuItem::create(['business_id' => $this->business->id, 'category_id' => $this->item->category_id, 'name' => 'Fries', 'price' => 200, 'is_available' => true, 'sort_order' => 2]);
        $this->upload()->assertOk();
        $this->upload($second)->assertOk();
        $firstPath = $this->item->fresh()->image_path;
        $secondPath = $second->fresh()->image_path;

        $this->api()->deleteJson('/api/v1/restaurant/menu/'.$this->item->id)->assertOk();
        Storage::disk('public')->assertMissing($firstPath);

        $this->api()->postJson('/api/v1/restaurant/menu/items/bulk-delete', ['ids' => [$second->id]])->assertOk();
        Storage::disk('public')->assertMissing($secondPath);
    }

    public function test_the_media_address_of_an_unknown_or_pictureless_dish_is_a_404(): void
    {
        $this->get('/api/v1/media/menu-items/'.$this->item->id)->assertNotFound();
        $this->get('/api/v1/media/menu-items/00000000-0000-0000-0000-000000000000')->assertNotFound();
    }
}
