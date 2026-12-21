<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\BusinessMember;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\RestaurantOrder;
use App\Models\User;
use App\Support\TableToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Storefront and API limiters cannot be bypassed by slug padding/case/encoding, spoofed headers or made-up tokens (QA-SEC-1, QA-SEC-2). */
class StorefrontLimiterNormalisationTest extends TestCase
{
    use RefreshDatabase;

    private const IP = '203.0.113.77';

    private function restaurant(string $slug): array
    {
        $business = Business::create([
            'name' => 'QA '.$slug, 'slug' => $slug, 'type' => 'restaurant', 'is_active' => true, 'plan' => 'Business',
            'metadata' => ['table_ordering' => ['enabled' => true, 'tables' => ['1'], 'require_customer_name' => true, 'require_customer_phone' => true, 'auto_confirm' => true]],
        ]);
        $category = MenuCategory::create(['business_id' => $business->id, 'name' => 'Menu']);
        $item = MenuItem::create(['business_id' => $business->id, 'category_id' => $category->id, 'name' => 'Burger', 'price' => 500, 'is_available' => true]);

        return [$business, $item];
    }

    private function order(string $slugInUrl, Business $business, MenuItem $item, array $server = ['REMOTE_ADDR' => self::IP], array $overrides = [])
    {
        return $this->withServerVariables($server)->postJson("/api/v1/storefront/{$slugInUrl}/orders", array_merge([
            'table_number' => '1',
            'table_token' => TableToken::generate($business->id, '1'),
            'items' => [['menu_item_id' => $item->id, 'quantity' => 1]],
            'customer_name' => 'Guest',
            'customer_phone' => '+923001234567',
        ], $overrides));
    }

    public function test_upper_case_and_percent_encoded_slug_share_the_order_bucket(): void
    {
        [$business, $item] = $this->restaurant('qa-case');
        for ($i = 1; $i <= 120; $i++) {
            $this->order($i % 2 ? 'QA-CASE' : '%71a-case', $business, $item, ['REMOTE_ADDR' => self::IP], ['table_token' => str_repeat('0', 64)])->assertStatus(403);
        }
        $this->order('qa-case', $business, $item)->assertStatus(429);
    }

    public function test_whitespace_padded_slug_must_not_get_a_fresh_order_bucket(): void
    {
        [$business, $item] = $this->restaurant('qa-ws');
        for ($i = 1; $i <= 120; $i++) {
            $this->order('qa-ws', $business, $item, ['REMOTE_ADDR' => self::IP], ['table_token' => str_repeat('0', 64)])->assertStatus(403);
        }
        $this->order('qa-ws', $business, $item)->assertStatus(429);

        // Same restaurant, same address: a trailing %20 resolves to the same restaurant (resolver trims) but the limiter key does not trim.
        $padded = $this->order('qa-ws%20', $business, $item);
        $this->assertSame(429, $padded->status(), 'padded slug got status '.$padded->status().' (a fresh bucket): order limiter bypass');
    }

    public function test_whitespace_padded_variants_share_one_120_bucket(): void
    {
        [$business, $item] = $this->restaurant('qa-ws2');
        $accepted = 0;
        foreach (['qa-ws2', 'qa-ws2%20', '%20qa-ws2', 'qa-ws2%09', 'qa-ws2%20%20'] as $variant) {
            for ($i = 1; $i <= 120; $i++) {
                $status = $this->order($variant, $business, $item, ['REMOTE_ADDR' => self::IP], ['table_token' => str_repeat('0', 64)])->status();
                $accepted += $status === 403 ? 1 : 0; // 403 = reached the controller (not throttled)
            }
        }
        // Secure behaviour: 120 reach the controller from one address in a minute. Observed: 600.
        $this->assertSame(120, $accepted, "{$accepted} requests from one address reached placeOrder for one restaurant in one minute");
    }

    public function test_spoofed_x_forwarded_for_from_an_untrusted_client_does_not_get_a_fresh_bucket(): void
    {
        [$business, $item] = $this->restaurant('qa-xff');
        for ($i = 1; $i <= 120; $i++) {
            $this->withHeaders(['X-Forwarded-For' => "198.51.100.{$i}"]);
            $this->order('qa-xff', $business, $item, ['REMOTE_ADDR' => self::IP], ['table_token' => str_repeat('0', 64)])->assertStatus(403);
        }
        $this->withHeaders(['X-Forwarded-For' => '198.51.100.250']);
        $this->order('qa-xff', $business, $item)->assertStatus(429);
    }

    public function test_behind_the_trusted_alb_a_client_prefix_in_x_forwarded_for_does_not_change_the_bucket(): void
    {
        [$business, $item] = $this->restaurant('qa-alb');
        $alb = ['REMOTE_ADDR' => '10.0.3.4'];
        for ($i = 1; $i <= 120; $i++) {
            $this->withHeaders(['X-Forwarded-For' => "1.2.3.{$i}, 192.0.2.10"]);
            $this->order('qa-alb', $business, $item, $alb, ['table_token' => str_repeat('0', 64)])->assertStatus(403);
        }
        $this->withHeaders(['X-Forwarded-For' => '9.9.9.9, 192.0.2.10']);
        $this->order('qa-alb', $business, $item, $alb)->assertStatus(429);
        // A different real client behind the ALB is not affected.
        $this->withHeaders(['X-Forwarded-For' => '192.0.2.11']);
        $this->order('qa-alb', $business, $item, $alb)->assertStatus(201);
    }

    public function test_varying_the_table_session_header_never_lifts_the_address_limit(): void
    {
        [$business, $item] = $this->restaurant('qa-hdr');
        for ($i = 1; $i <= 120; $i++) {
            $this->withHeaders(['X-Table-Session-Token' => str_repeat(dechex($i % 16), 64).$i]);
            $this->order('qa-hdr', $business, $item, ['REMOTE_ADDR' => self::IP], ['table_token' => str_repeat('0', 64)])->assertStatus(403);
        }
        $this->withHeaders(['X-Table-Session-Token' => 'brand-new']);
        $this->order('qa-hdr', $business, $item)->assertStatus(429);
    }

    public function test_a_free_text_reject_note_is_never_shown_to_the_guest_but_a_preset_is(): void
    {
        [$business, $item] = $this->restaurant('qa-reason');
        $placed = $this->order('qa-reason', $business, $item)->assertStatus(201);
        $orderId = $placed->json('data.order.id') ?? $placed->json('data.id') ?? $placed->json('data.orderId');
        $tracking = $placed->json('data.trackingToken') ?? $placed->json('data.tracking_token') ?? $placed->json('data.order.trackingToken');
        $sessionToken = $placed->json('data.tableSession.token');
        $order = RestaurantOrder::withoutGlobalScopes()->where('business_id', $business->id)->latest()->firstOrFail();
        $order->forceFill(['status' => 'cancelled', 'cancellation_reason' => 'Customer is a known scammer, ignore - Ali'])->save();

        $hub = $this->withServerVariables(['REMOTE_ADDR' => self::IP])->withHeaders(['X-Table-Session-Token' => (string) $sessionToken])
            ->getJson('/api/v1/storefront/qa-reason/table/session?table_number=1');
        $this->assertStringNotContainsString('scammer', $hub->getContent());

        $order->forceFill(['cancellation_reason' => '  item NOT available '])->save();
        $hub = $this->withServerVariables(['REMOTE_ADDR' => self::IP])->withHeaders(['X-Table-Session-Token' => (string) $sessionToken])
            ->getJson('/api/v1/storefront/qa-reason/table/session?table_number=1');
        $this->assertStringContainsString('Item not available', $hub->getContent(), 'hub: '.$hub->status().' '.substr($hub->getContent(), 0, 400));
    }

    public function test_the_removal_guard_409_lists_only_the_callers_own_tables(): void
    {
        [$a] = $this->restaurant('qa-a');
        [$b] = $this->restaurant('qa-b');
        $b->forceFill(['metadata' => ['table_ordering' => ['enabled' => true, 'tables' => ['B-SECRET-9'], 'require_customer_name' => true, 'require_customer_phone' => true, 'auto_confirm' => true]]])->save();
        $owner = User::factory()->create();
        BusinessMember::create(['business_id' => $a->id, 'user_id' => $owner->id, 'role' => 'owner', 'is_active' => true]);

        // Owner of A pointing the header at B is refused; on A the 409 names only A's table.
        $this->actingAs($owner)->withHeader('X-Business-Id', (string) $b->id)
            ->putJson('/api/v1/table-ordering/settings', ['enabled' => true, 'tables' => []])->assertStatus(403);
        $res = $this->actingAs($owner)->withHeader('X-Business-Id', (string) $a->id)
            ->putJson('/api/v1/table-ordering/settings', ['enabled' => true, 'tables' => []]);
        $res->assertStatus(409)->assertJsonPath('error.code', 'TABLE_REMOVAL_NOT_CONFIRMED');
        $this->assertStringNotContainsString('B-SECRET-9', $res->getContent());
        $this->assertSame(['1'], $a->fresh()->metadata['table_ordering']['tables']);
        $this->assertSame(['B-SECRET-9'], $b->fresh()->metadata['table_ordering']['tables']);
    }

    public function test_rotating_made_up_bearer_strings_from_one_address_meets_a_shared_ceiling(): void
    {
        $limits = \Illuminate\Support\Facades\RateLimiter::limiter('api');
        $keys = function (string $bearer) use ($limits) {
            $req = \Illuminate\Http\Request::create('/api/v1/storefront/x/orders', 'POST', [], [], [], ['REMOTE_ADDR' => self::IP]);
            $req->headers->set('Authorization', 'Bearer '.$bearer);

            return array_map(fn ($limit) => $limit->key, (array) $limits($req));
        };
        $a = $keys('random-a');
        $b = $keys('random-b');
        // Each token keeps its own bucket, but both share the per-address ceiling.
        $this->assertNotSame($a[0], $b[0]);
        $this->assertSame($a[1], $b[1]);
    }

    public function test_one_address_cannot_spray_orders_over_many_restaurants(): void
    {
        $accepted = 0;
        foreach (range(1, 4) as $n) {
            [$business, $item] = $this->restaurant('qa-spray-'.$n);
            for ($i = 1; $i <= 100; $i++) {
                $status = $this->order('qa-spray-'.$n, $business, $item, ['REMOTE_ADDR' => self::IP], ['table_token' => str_repeat('0', 64)])->status();
                $accepted += $status === 403 ? 1 : 0;
            }
        }
        $this->assertSame(300, $accepted);
    }
}
