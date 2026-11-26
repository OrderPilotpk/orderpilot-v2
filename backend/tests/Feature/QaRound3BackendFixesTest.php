<?php

namespace Tests\Feature;

use App\Mail\ResetPasswordMail;
use App\Models\Business;
use App\Models\BusinessMember;
use App\Models\Customer;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\RestaurantOrder;
use App\Models\User;
use App\Rules\PhoneNumberLike;
use App\Services\AuthService;
use App\Support\LikeSearch;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Validator;
use Tests\TestCase;

/** Backend fixes from the third QA pass: filters, wording, limits and wildcard-safe search. */
class QaRound3BackendFixesTest extends TestCase
{
    use RefreshDatabase;

    private Business $business;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->business = Business::create([
            'name' => 'Round3 Cafe', 'slug' => 'round3-cafe', 'type' => 'restaurant', 'currency' => 'PKR',
            'is_active' => true, 'plan' => 'Business', 'approval_status' => 'approved', 'ai_enabled' => true,
        ]);
        $this->owner = User::factory()->create();
        BusinessMember::create(['business_id' => $this->business->id, 'user_id' => $this->owner->id, 'role' => 'owner', 'is_active' => true]);
    }

    private function ownerCall(): static
    {
        return $this->actingAs($this->owner)->withHeader('X-Business-Id', $this->business->id);
    }

    // ---- 1. AI usage "enabled / disabled" filter --------------------------------------------------------------

    public function test_ai_usage_businesses_filter_accepts_true_false_and_1_0(): void
    {
        $admin = User::factory()->create(['is_superadmin' => true]);
        $off = Business::create(['name' => 'Ai Off Co', 'slug' => 'ai-off-co', 'type' => 'restaurant', 'is_active' => true, 'ai_enabled' => false]);

        foreach (['true', '1'] as $enabled) {
            $ids = collect($this->actingAs($admin)->getJson('/api/v1/superadmin/ai/businesses?ai_enabled='.$enabled)->assertOk()->json('data'))->pluck('id');
            $this->assertTrue($ids->contains($this->business->id), "ai_enabled={$enabled} lists the enabled business");
            $this->assertFalse($ids->contains($off->id), "ai_enabled={$enabled} hides the disabled business");
        }
        foreach (['false', '0'] as $disabled) {
            $ids = collect($this->actingAs($admin)->getJson('/api/v1/superadmin/ai/businesses?ai_enabled='.$disabled)->assertOk()->json('data'))->pluck('id');
            $this->assertTrue($ids->contains($off->id), "ai_enabled={$disabled} lists the disabled business");
            $this->assertFalse($ids->contains($this->business->id), "ai_enabled={$disabled} hides the enabled business");
        }

        $this->actingAs($admin)->getJson('/api/v1/superadmin/ai/businesses?errors_only=true&byok_only=false')->assertOk();
        $this->actingAs($admin)->getJson('/api/v1/superadmin/ai/businesses?ai_enabled=maybe')->assertStatus(422);
    }

    // ---- 2. Password reset mail wording -------------------------------------------------------------------------

    public function test_reset_mail_states_the_same_validity_as_the_code_check(): void
    {
        $html = (new ResetPasswordMail('123456', 'Sam', 'sam@example.com'))->render();

        $this->assertSame(15, AuthService::PASSWORD_RESET_CODE_MINUTES);
        $this->assertStringContainsString('valid for <strong>'.AuthService::PASSWORD_RESET_CODE_MINUTES.' minutes</strong>', $html);
        $this->assertStringNotContainsString('60 minutes', $html);
    }

    public function test_reset_code_older_than_the_stated_validity_is_refused_and_a_fresh_one_works(): void
    {
        $user = User::factory()->create(['email' => 'late@example.com']);
        $insert = fn ($minutesAgo) => \DB::table('password_reset_tokens')->updateOrInsert(
            ['email' => $user->email],
            ['token' => \Hash::make('654321'), 'created_at' => now()->subMinutes($minutesAgo)],
        );

        $insert(AuthService::PASSWORD_RESET_CODE_MINUTES + 2);
        $this->assertFalse(app(AuthService::class)->resetPassword($user->email, '654321', 'Brand-new-Pass1!'));

        $insert(AuthService::PASSWORD_RESET_CODE_MINUTES - 2);
        $this->assertTrue(app(AuthService::class)->resetPassword($user->email, '654321', 'Brand-new-Pass1!'));
    }

    // ---- 6. Limits ----------------------------------------------------------------------------------------------

    public function test_menu_item_price_has_a_ceiling_but_zero_and_normal_prices_still_work(): void
    {
        $category = MenuCategory::create(['business_id' => $this->business->id, 'name' => 'Mains']);
        $base = ['category_id' => $category->id, 'name' => 'Karahi'];

        $this->ownerCall()->postJson('/api/v1/restaurant/menu', $base + ['price' => 1_000_000_000_000_000])
            ->assertStatus(422)->tap(fn ($r) => $this->assertArrayHasKey('price', $r->json('error.details')))
            ->assertJsonPath('error.details.price.0', 'The price cannot be more than Rs. 10,000,000.');
        $this->ownerCall()->postJson('/api/v1/restaurant/menu', $base + ['price' => 10_000_001])->assertStatus(422);
        $this->ownerCall()->postJson('/api/v1/restaurant/menu', ['name' => 'Big variant', 'price' => 100, 'category_id' => $category->id, 'variants' => [['name' => 'Huge', 'price_override' => 99_999_999]]])
            ->assertStatus(422)->tap(fn ($r) => $this->assertArrayHasKey('variants.0.price_override', $r->json('error.details')));
        $this->ownerCall()->postJson('/api/v1/restaurant/menu', ['name' => 'Big addon', 'price' => 100, 'category_id' => $category->id, 'add_ons' => [['name' => 'Huge', 'price' => 99_999_999]]])
            ->assertStatus(422)->tap(fn ($r) => $this->assertArrayHasKey('add_ons.0.price', $r->json('error.details')));

        $this->ownerCall()->postJson('/api/v1/restaurant/menu', $base + ['price' => 10_000_000])->assertSuccessful();
        $this->ownerCall()->postJson('/api/v1/restaurant/menu', ['name' => 'Free water', 'price' => 0, 'category_id' => $category->id])->assertSuccessful();

        $item = MenuItem::where('business_id', $this->business->id)->where('name', 'Karahi')->firstOrFail();
        $this->ownerCall()->patchJson('/api/v1/restaurant/menu/'.$item->id, ['price' => 20_000_000])->assertStatus(422)->tap(fn ($r) => $this->assertArrayHasKey('price', $r->json('error.details')));
        $this->ownerCall()->patchJson('/api/v1/restaurant/menu/'.$item->id, ['price' => 450])->assertSuccessful();
    }

    public function test_deal_price_has_a_ceiling(): void
    {
        $this->ownerCall()->postJson('/api/v1/restaurant/menu/deals', ['name' => 'Mega', 'price' => 20_000_000])
            ->assertStatus(422)->assertJsonPath('error.details.price.0', 'The deal price cannot be more than Rs. 10,000,000.');
        $this->ownerCall()->postJson('/api/v1/restaurant/menu/deals', ['name' => 'Fine', 'price' => 1999])->assertSuccessful();
    }

    public function test_business_phone_must_look_like_a_phone_number(): void
    {
        foreach (['abcdef', '12345', '+92 300 abc', '1234567890123456789012', '++923001234567'] as $bad) {
            $this->ownerCall()->patchJson('/api/v1/workspace', ['phone' => $bad])->assertStatus(422)->tap(fn ($r) => $this->assertArrayHasKey('phone', $r->json('error.details')));
        }
        foreach (['+92 300 1234567', '0300-1234567', '(042) 3555 1234', '03001234567'] as $good) {
            $this->ownerCall()->patchJson('/api/v1/workspace', ['phone' => $good])->assertOk();
        }
        $this->ownerCall()->patchJson('/api/v1/workspace', ['phone' => ''])->assertOk();
    }

    public function test_phone_rule_unit(): void
    {
        $passes = fn ($v) => Validator::make(['p' => $v], ['p' => [new PhoneNumberLike]])->passes();
        $this->assertTrue($passes('+923001234567'));
        $this->assertTrue($passes('300 123 4567'));
        $this->assertFalse($passes('call me'));
        $this->assertFalse($passes('123456'));
    }

    // ---- 7. "required" instead of "must be a string" ----------------------------------------------------------------

    public function test_empty_names_say_required_on_the_edit_forms(): void
    {
        $category = MenuCategory::create(['business_id' => $this->business->id, 'name' => 'Starters']);
        $item = MenuItem::create(['business_id' => $this->business->id, 'category_id' => $category->id, 'name' => 'Soup', 'price' => 100, 'is_available' => true]);
        $customer = Customer::create(['business_id' => $this->business->id, 'name' => 'Ali', 'phone' => '+923001230000']);

        $this->ownerCall()->patchJson('/api/v1/workspace', ['name' => ''])->assertStatus(422)->assertJsonPath('error.details.name.0', 'The name field is required.');
        $this->ownerCall()->patchJson('/api/v1/restaurant/menu/'.$item->id, ['name' => ''])->assertStatus(422)->assertJsonPath('error.details.name.0', 'The name field is required.');
        $this->ownerCall()->patchJson('/api/v1/restaurant/menu/categories/'.$category->id, ['name' => ''])->assertStatus(422)->assertJsonPath('error.details.name.0', 'The name field is required.');
        $this->ownerCall()->patchJson('/api/v1/customers/'.$customer->id, ['name' => ''])->assertStatus(422)->assertJsonPath('error.details.name.0', 'The name field is required.');
        $this->actingAs($this->owner)->patchJson('/api/v1/auth/me', ['name' => ''])->assertStatus(422)->assertJsonPath('error.details.name.0', 'The name field is required.');

        // A real edit still works, and leaving the name out of the request still means "unchanged".
        $this->ownerCall()->patchJson('/api/v1/customers/'.$customer->id, ['name' => 'Ali Khan'])->assertOk();
        $this->ownerCall()->patchJson('/api/v1/customers/'.$customer->id, ['notes' => 'VIP'])->assertOk();
    }

    // ---- 14. Search wildcards ------------------------------------------------------------------------------------

    private function order(string $number, ?string $address = null, ?Customer $customer = null): RestaurantOrder
    {
        $customer ??= Customer::create(['business_id' => $this->business->id, 'name' => 'Guest '.$number, 'phone' => '+92300'.random_int(1000000, 9999999)]);

        return RestaurantOrder::create([
            'business_id' => $this->business->id, 'customer_id' => $customer->id, 'order_number' => $number, 'status' => 'new',
            'subtotal' => 100, 'total' => 100, 'placed_at' => now(), 'delivery_address' => $address,
        ]);
    }

    public function test_order_search_treats_percent_and_underscore_as_plain_characters(): void
    {
        $this->order('OP-0001', 'House 5, Main Road');
        $this->order('OP-0002', '100% organic street');
        $this->order('OP-0003', 'Block A_B corner');

        $numbers = fn (string $q) => collect($this->ownerCall()->getJson('/api/v1/restaurant/orders?search='.urlencode($q))->assertOk()->json('data'))->pluck('orderNumber')->sort()->values()->all();

        $this->assertSame(['OP-0002'], $numbers('%'));
        $this->assertSame(['OP-0003'], $numbers('_'));
        $this->assertSame(['OP-0003'], $numbers('A_B'));
        $this->assertSame([], $numbers('A_C'));
        $this->assertSame(['OP-0001'], $numbers('Main Road'));
        $this->assertSame(['OP-0001', 'OP-0002', 'OP-0003'], $numbers('OP-000'));
    }

    public function test_customer_search_treats_percent_and_underscore_as_plain_characters(): void
    {
        Customer::create(['business_id' => $this->business->id, 'name' => 'Plain Person', 'phone' => '+923001111111']);
        Customer::create(['business_id' => $this->business->id, 'name' => '50% Discount Dan', 'phone' => '+923002222222']);
        Customer::create(['business_id' => $this->business->id, 'name' => 'snake_case Sam', 'phone' => '+923003333333']);

        $names = fn (string $q) => collect($this->ownerCall()->getJson('/api/v1/customers?search='.urlencode($q))->assertOk()->json('data'))->pluck('name')->sort()->values()->all();

        $this->assertSame(['50% Discount Dan'], $names('%'));
        $this->assertSame(['snake_case Sam'], $names('_'));
        $this->assertSame(['Plain Person'], $names('Plain'));
    }

    public function test_like_search_helper_escapes_its_special_characters(): void
    {
        $this->assertSame('%a!%b!_c!!d%', LikeSearch::contains('a%b_c!d'));
    }
}
