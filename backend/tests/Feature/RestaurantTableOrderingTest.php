<?php

namespace Tests\Feature;

use App\Domain\Restaurant\Services\RestaurantOrderStateMachine;
use App\Http\Middleware\ThrottlePublicOrderTracking;
use App\Models\Business;
use App\Models\BusinessMember;
use App\Models\BusinessStorefrontDomain;
use App\Models\Customer;
use App\Models\MenuCategory;
use App\Models\MenuDeal;
use App\Models\MenuDealItem;
use App\Models\MenuItem;
use App\Models\MenuItemAddOn;
use App\Models\MenuItemVariant;
use App\Models\RestaurantOrder;
use App\Models\RestaurantOrderItem;
use App\Models\User;
use App\Support\StorefrontHostname;
use App\Support\TableToken;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Tests\TestCase;

class RestaurantTableOrderingTest extends TestCase
{
    use RefreshDatabase;

    private Business $business;

    private User $owner;

    private User $manager;

    private User $operator;

    private MenuItem $item;

    protected function setUp(): void
    {
        parent::setUp();

        $this->business = Business::create([
            'name' => 'Table Test Restaurant',
            'slug' => 'table-test-restaurant',
            'type' => 'restaurant',
            'is_active' => true,
            'plan' => 'Business',
            'metadata' => [
                'table_ordering' => [
                    'enabled' => true,
                    'tables' => ['1', '2'],
                    'require_customer_name' => true,
                    'require_customer_phone' => true,
                    'auto_confirm' => true,
                ],
            ],
        ]);

        $this->owner = $this->createMember('owner');
        $this->manager = $this->createMember('manager');
        $this->operator = $this->createMember('operator');

        $category = MenuCategory::create([
            'business_id' => $this->business->id,
            'name' => 'Test Menu',
        ]);

        $this->item = MenuItem::create([
            'business_id' => $this->business->id,
            'category_id' => $category->id,
            'name' => 'Test Burger',
            'price' => 500,
            'is_available' => true,
        ]);
    }

    public function test_owner_manager_and_operator_use_the_resolved_business_for_settings(): void
    {
        $this->actingAsMember($this->owner)
            ->getJson('/api/v1/table-ordering/settings')
            ->assertOk()
            ->assertJsonPath('data.business_slug', 'table-test-restaurant');

        $this->actingAsMember($this->manager)
            ->putJson('/api/v1/table-ordering/settings', $this->settingsPayload(['require_customer_name' => true]))
            ->assertOk();

        $this->actingAsMember($this->operator)
            ->getJson('/api/v1/table-ordering/settings')
            ->assertOk()
            ->assertJsonPath('data.require_customer_name', true);

        $this->actingAsMember($this->operator)
            ->putJson('/api/v1/table-ordering/settings', $this->settingsPayload())
            ->assertStatus(403);
    }

    public function test_table_qr_credentials_are_redacted_for_operator_but_available_to_managers(): void
    {
        $ownerResponse = $this->actingAsMember($this->owner)
            ->getJson('/api/v1/table-ordering/settings')
            ->assertOk()
            ->assertJsonPath('data.can_manage_credentials', true);
        $this->assertNotEmpty($ownerResponse->json('data.tables.0.tableToken'));
        $this->assertStringContainsString('table_token=', (string) $ownerResponse->json('data.tables.0.url'));

        $managerResponse = $this->actingAsMember($this->manager)
            ->getJson('/api/v1/table-ordering/settings')
            ->assertOk()
            ->assertJsonPath('data.can_manage_credentials', true);
        $this->assertNotEmpty($managerResponse->json('data.tables.0.tableToken'));

        $this->actingAsMember($this->operator)
            ->getJson('/api/v1/table-ordering/settings')
            ->assertOk()
            ->assertJsonPath('data.can_manage_credentials', false)
            ->assertJsonMissingPath('data.tables.0.tableToken')
            ->assertJsonMissingPath('data.tables.0.url');
    }

    public function test_custom_hostname_resolves_only_its_authoritative_business(): void
    {
        BusinessStorefrontDomain::create([
            'business_id' => $this->business->id,
            'hostname' => 'ORDER.Table-Test.Example.COM.',
            'status' => BusinessStorefrontDomain::STATUS_ACTIVE,
            'is_active' => true,
            'is_verified' => true,
            'is_primary' => true,
        ]);

        $this->getJson('http://order.table-test.example.com/api/v1/storefront/table-test-restaurant/menu')
            ->assertOk()
            ->assertJsonPath('data.restaurant.slug', 'table-test-restaurant');

        $this->getJson('http://order.table-test.example.com/api/v1/storefront/wrong-business/menu')
            ->assertStatus(404);

        $this->getJson('http://unknown.example.com/api/v1/storefront/table-test-restaurant/menu')
            ->assertStatus(404);
    }

    public function test_forwarded_storefront_hostname_resolves_the_authoritative_custom_domain(): void
    {
        BusinessStorefrontDomain::create([
            'business_id' => $this->business->id,
            'hostname' => 'order.table-test.example.com',
            'status' => BusinessStorefrontDomain::STATUS_ACTIVE,
            'is_active' => true,
            'is_verified' => true,
            'is_primary' => true,
        ]);

        $this->withHeaders(['X-Storefront-Host' => 'order.table-test.example.com'])
            ->getJson('/api/v1/storefront/table-test-restaurant/menu')
            ->assertOk()
            ->assertJsonPath('data.restaurant.slug', 'table-test-restaurant');

        $this->withHeaders(['X-Storefront-Host' => 'unknown.example.com'])
            ->getJson('/api/v1/storefront/table-test-restaurant/menu')
            ->assertStatus(404);
    }

    public function test_canonical_slug_host_resolves_exact_business_and_unknown_slug_is_not_found(): void
    {
        $this->getJson('https://table-test-restaurant.orderpilot.pk/api/v1/storefront/table-test-restaurant/menu')
            ->assertOk()
            ->assertJsonPath('data.restaurant.slug', 'table-test-restaurant');

        $this->getJson('https://unknown-restaurant.orderpilot.pk/api/v1/storefront/unknown-restaurant/menu')
            ->assertStatus(404);
    }

    public function test_owner_can_configure_custom_domain_but_it_stays_inactive_until_dns_verification(): void
    {
        $this->actingAsMember($this->owner)
            ->putJson('/api/v1/table-ordering/domain', ['hostname' => 'order.custom-example.com'])
            ->assertOk()
            ->assertJsonPath('data.hostname', 'order.custom-example.com')
            ->assertJsonPath('data.status', 'pending_dns')
            ->assertJsonPath('data.is_active', false);

        $settings = $this->actingAsMember($this->owner)
            ->getJson('/api/v1/table-ordering/settings')
            ->assertOk();
        $this->assertStringContainsString('table-test-restaurant.orderpilot.pk', (string) $settings->json('data.tables.0.url'));
    }

    public function test_custom_domain_requires_a_valid_hostname_and_owner_or_manager_access(): void
    {
        $this->actingAsMember($this->owner)
            ->putJson('/api/v1/table-ordering/domain', ['hostname' => 'https://order.example.com/path'])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'INVALID_STOREFRONT_DOMAIN');

        $this->actingAsMember($this->operator)
            ->putJson('/api/v1/table-ordering/domain', ['hostname' => 'order.example.com'])
            ->assertStatus(403);
    }

    public function test_domain_changes_preserve_old_verified_hostnames_for_printed_qr_codes(): void
    {
        BusinessStorefrontDomain::create([
            'business_id' => $this->business->id,
            'hostname' => 'old.table-test.example.com',
            'status' => BusinessStorefrontDomain::STATUS_ACTIVE,
            'is_active' => true,
            'is_verified' => true,
            'is_primary' => true,
        ]);

        $this->actingAsMember($this->owner)
            ->putJson('/api/v1/table-ordering/domain', ['hostname' => 'new.table-test.example.com'])
            ->assertOk()
            ->assertJsonPath('data.is_active', false)
            ->assertJsonPath('data.is_primary', true);

        $settings = $this->actingAsMember($this->owner)
            ->getJson('/api/v1/table-ordering/settings')
            ->assertOk();
        $this->assertStringContainsString('table-test-restaurant.orderpilot.pk', (string) $settings->json('data.tables.0.url'));

        $this->getJson('http://old.table-test.example.com/api/v1/storefront/table-test-restaurant/menu')
            ->assertOk();

        $this->actingAsMember($this->owner)
            ->putJson('/api/v1/table-ordering/domain', ['hostname' => null])
            ->assertOk()
            ->assertJsonPath('data.hostname', null);

        $this->getJson('http://old.table-test.example.com/api/v1/storefront/table-test-restaurant/menu')
            ->assertOk();
    }

    public function test_unverified_active_domain_never_becomes_a_storefront_authority(): void
    {
        BusinessStorefrontDomain::create([
            'business_id' => $this->business->id,
            'hostname' => 'unverified.table-test.example.com',
            'status' => BusinessStorefrontDomain::STATUS_PENDING_DNS,
            'is_active' => true,
            'is_verified' => false,
            'is_primary' => true,
        ]);

        $this->getJson('http://unverified.table-test.example.com/api/v1/storefront/table-test-restaurant/menu')
            ->assertStatus(404);
    }

    public function test_custom_hostname_status_and_normalized_uniqueness_are_authoritative(): void
    {
        $domain = BusinessStorefrontDomain::create([
            'business_id' => $this->business->id,
            'hostname' => 'order.table-test.example.com',
            'status' => BusinessStorefrontDomain::STATUS_ACTIVE,
            'is_active' => true,
            'is_verified' => true,
            'is_primary' => true,
        ]);
        $this->assertSame('order.table-test.example.com', $domain->hostname);

        $domain->update(['is_active' => false]);
        $this->getJson('http://order.table-test.example.com/api/v1/storefront/table-test-restaurant/menu')
            ->assertStatus(404);

        $domain->delete();
        $this->getJson('http://order.table-test.example.com/api/v1/storefront/table-test-restaurant/menu')
            ->assertStatus(404);

        $this->expectException(\InvalidArgumentException::class);
        StorefrontHostname::normalize('https://order.table-test.example.com/menu');
    }

    public function test_normalized_custom_hostname_cannot_be_owned_twice(): void
    {
        BusinessStorefrontDomain::create([
            'business_id' => $this->business->id,
            'hostname' => 'Order.Table-Test.Example.COM',
            'status' => BusinessStorefrontDomain::STATUS_ACTIVE,
            'is_active' => true,
            'is_verified' => true,
            'is_primary' => true,
        ]);

        $this->expectException(QueryException::class);
        BusinessStorefrontDomain::create([
            'business_id' => $this->business->id,
            'hostname' => 'order.table-test.example.com.',
        ]);
    }

    public function test_wrong_tenant_inactive_membership_and_missing_tenant_context_are_rejected(): void
    {
        $otherBusiness = Business::create([
            'name' => 'Other Restaurant',
            'slug' => 'other-restaurant',
            'type' => 'restaurant',
            'is_active' => true,
        ]);

        $this->actingAsMember($this->owner, $otherBusiness)
            ->getJson('/api/v1/table-ordering/settings')
            ->assertStatus(403)
            ->assertJsonPath('error.code', 'FORBIDDEN_WORKSPACE');

        BusinessMember::where('business_id', $this->business->id)
            ->where('user_id', $this->manager->id)
            ->update(['is_active' => false]);

        $this->actingAsMember($this->manager)
            ->getJson('/api/v1/table-ordering/settings')
            ->assertStatus(403)
            ->assertJsonPath('error.code', 'FORBIDDEN_WORKSPACE');

        $unassignedUser = User::factory()->create();
        $this->actingAs($unassignedUser)
            ->getJson('/api/v1/table-ordering/settings')
            ->assertStatus(403)
            ->assertJsonPath('error.code', 'FORBIDDEN_WORKSPACE');
    }

    public function test_required_customer_name_rejects_missing_and_whitespace_without_side_effects(): void
    {
        $this->updateTableSettings(['require_customer_name' => true]);
        $before = $this->counts();

        foreach ([['customer_name' => null], ['customer_name' => '   ']] as $customerData) {
            $this->postOrder($customerData)
                ->assertStatus(422)
                ->assertJsonPath('error.code', 'CUSTOMER_NAME_REQUIRED');
        }

        $this->assertSame($before, $this->counts());
    }

    public function test_table_ordering_requires_customer_name(): void
    {
        $before = $this->counts();
        $this->postOrder(['customer_name' => null])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'CUSTOMER_NAME_REQUIRED');
        $this->assertSame($before, $this->counts());
    }

    public function test_required_customer_phone_rejects_missing_without_side_effects(): void
    {
        $this->updateTableSettings(['require_customer_phone' => true]);
        $before = $this->counts();

        $this->postOrder(['customer_phone' => '   '])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'CUSTOMER_PHONE_REQUIRED');

        $this->assertSame($before, $this->counts());
    }

    public function test_table_ordering_requires_customer_phone(): void
    {
        $before = $this->counts();
        $this->postOrder(['customer_name' => 'A Customer', 'customer_phone' => null])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'CUSTOMER_PHONE_REQUIRED');
        $this->assertSame($before, $this->counts());
    }

    public function test_both_required_fields_must_be_present_and_valid_order_succeeds(): void
    {
        $this->updateTableSettings([
            'require_customer_name' => true,
            'require_customer_phone' => true,
        ]);

        $this->postOrder(['customer_name' => null])->assertStatus(422)->assertJsonPath('error.code', 'CUSTOMER_NAME_REQUIRED');
        $this->postOrder(['customer_name' => 'A Customer', 'customer_phone' => null])->assertStatus(422)->assertJsonPath('error.code', 'CUSTOMER_PHONE_REQUIRED');
        $this->postOrder(['customer_name' => 'A Customer', 'customer_phone' => '+923001234567'])
            ->assertCreated();
    }

    public function test_disabled_table_ordering_rejects_public_order_without_side_effects(): void
    {
        $this->updateTableSettings(['enabled' => false]);
        $before = $this->counts();

        $this->postOrder()->assertStatus(403)->assertJsonPath('error.code', 'TABLE_ORDERING_DISABLED');

        $this->assertSame($before, $this->counts());
    }

    public function test_invalid_table_and_token_combinations_are_rejected_without_side_effects(): void
    {
        $before = $this->counts();

        $this->postJson('/api/v1/storefront/table-test-restaurant/orders', [
            'table_number' => '1',
            'token' => TableToken::generate($this->business->id, '1'),
            'items' => [['menu_item_id' => $this->item->id, 'quantity' => 1]],
        ])->assertStatus(422)->assertJsonPath('error.code', 'CUSTOMER_NAME_REQUIRED');

        $this->postOrder(['table_number' => '99', 'table_token' => TableToken::generate($this->business->id, '99')])
            ->assertStatus(400)
            ->assertJsonPath('error.code', 'INVALID_TABLE');

        $this->postOrder(['table_token' => 'not-a-valid-token'])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'VALIDATION_ERROR');

        $this->postOrder(['table_number' => '2', 'table_token' => TableToken::generate($this->business->id, '1')])
            ->assertStatus(403)
            ->assertJsonPath('error.code', 'INVALID_TOKEN');

        $otherBusiness = Business::create([
            'name' => 'Token Owner Restaurant',
            'slug' => 'token-owner-restaurant',
            'type' => 'restaurant',
            'is_active' => true,
        ]);

        $this->postOrder(['table_token' => TableToken::generate($otherBusiness->id, '1')])
            ->assertStatus(403)
            ->assertJsonPath('error.code', 'INVALID_TOKEN');

        $this->assertSame($before, $this->counts());
    }

    public function test_table_settings_return_matching_context_specific_token_and_qr_url(): void
    {
        config(['app.url' => 'https://api.orderpilot.pk']);

        $response = $this->actingAsMember($this->owner)
            ->getJson('/api/v1/table-ordering/settings')
            ->assertOk();

        $table = $response->json('data.tables.0');

        $this->assertArrayHasKey('tableToken', $table);
        $this->assertArrayNotHasKey('token', $table);
        $this->assertSame('table-test-restaurant.orderpilot.pk', parse_url($table['url'], PHP_URL_HOST));
        $this->assertNotSame('api.orderpilot.pk', parse_url($table['url'], PHP_URL_HOST));
        $this->assertStringContainsString('table_token='.$table['tableToken'], $table['url']);
        $this->assertStringNotContainsString('&token=', $table['url']);
    }

    public function test_public_table_qr_validation_reuses_current_tenant_table_token_rules(): void
    {
        $tableToken = $this->settingsToken('1', $this->owner);

        $this->getJson("/api/v1/storefront/table-test-restaurant/table/validate?table=1&table_token={$tableToken}")
            ->assertOk()
            ->assertJsonPath('data.valid', true)
            ->assertJsonPath('data.table', '1');

        $this->getJson('/api/v1/storefront/table-test-restaurant/table/validate?table=1&table_token=wrong')
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'INVALID_TABLE_QR');
        $this->getJson('/api/v1/storefront/table-test-restaurant/table/validate?table=1')
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'INVALID_TABLE_QR');
        $this->getJson("/api/v1/storefront/table-test-restaurant/table/validate?table_token={$tableToken}")
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'INVALID_TABLE_QR');

        $otherBusiness = Business::create([
            'name' => 'Another QR Owner',
            'slug' => 'another-qr-owner',
            'type' => 'restaurant',
            'is_active' => true,
            'plan' => 'Business',
            'metadata' => ['table_ordering' => ['enabled' => true, 'tables' => ['1']]],
        ]);
        $otherToken = TableToken::generate($otherBusiness->id, '1');
        $this->getJson("/api/v1/storefront/table-test-restaurant/table/validate?table=1&table_token={$otherToken}")
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'INVALID_TABLE_QR');

        $this->actingAsMember($this->owner)
            ->postJson('/api/v1/table-ordering/tables/1/rotate-token')
            ->assertOk();
        $this->getJson("/api/v1/storefront/table-test-restaurant/table/validate?table=1&table_token={$tableToken}")
            ->assertStatus(422);

        $this->updateTableSettings(['tables' => ['2']]);
        $this->getJson("/api/v1/storefront/table-test-restaurant/table/validate?table=1&table_token={$tableToken}")
            ->assertStatus(422);

        $disabledToken = TableToken::generate($this->business->id, '1');
        $this->updateTableSettings(['tables' => ['1'], 'enabled' => false]);
        $this->getJson("/api/v1/storefront/table-test-restaurant/table/validate?table=1&table_token={$disabledToken}")
            ->assertStatus(422);
    }

    public function test_table_ordering_requires_plan_entitlement_for_qr_validation_and_ordering(): void
    {
        $this->business->update(['plan' => 'Starter']);
        $token = TableToken::generate($this->business->id, '1');

        $this->getJson("/api/v1/storefront/table-test-restaurant/table/validate?table=1&table_token={$token}")
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'INVALID_TABLE_QR');

        $before = $this->counts();
        $this->postOrder()->assertStatus(403)->assertJsonPath('error.code', 'TABLE_ORDERING_UNAVAILABLE');
        $this->assertSame($before, $this->counts());
    }

    public function test_superadmin_force_off_wins_over_valid_token_and_hides_qr_credentials(): void
    {
        $this->business->setFeatureOverride('table_ordering', false, 'maintenance');
        $token = TableToken::generate($this->business->id, '1');

        $this->getJson("/api/v1/storefront/table-test-restaurant/table/validate?table=1&table_token={$token}")
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'INVALID_TABLE_QR');
        // The saved tables stay listed (so a later save cannot drop them), but no QR credential is issued while forced off.
        $this->actingAsMember($this->owner)
            ->getJson('/api/v1/table-ordering/settings')
            ->assertOk()
            ->assertJsonCount(2, 'data.tables')
            ->assertJsonPath('data.tables.0.active', false)
            ->assertJsonMissingPath('data.tables.0.tableToken')
            ->assertJsonMissingPath('data.tables.0.url');
        $this->actingAsMember($this->owner)
            ->postJson('/api/v1/table-ordering/tables/1/rotate-token')
            ->assertStatus(403)
            ->assertJsonPath('error.code', 'TABLE_ORDERING_UNAVAILABLE');
    }

    public function test_valid_token_does_not_bypass_disabled_restaurant_toggle(): void
    {
        $token = TableToken::generate($this->business->id, '1');
        $this->updateTableSettings(['enabled' => false]);

        $this->getJson("/api/v1/storefront/table-test-restaurant/table/validate?table=1&table_token={$token}")
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'INVALID_TABLE_QR');
        $before = $this->counts();
        $this->postOrder(['table_token' => $token])
            ->assertStatus(403)
            ->assertJsonPath('error.code', 'TABLE_ORDERING_DISABLED');
        $this->assertSame($before, $this->counts());
    }

    public function test_disabled_dine_in_rejects_qr_entry_and_new_orders_while_preserving_existing_sessions_and_idempotent_retries(): void
    {
        $token = TableToken::generate($this->business->id, '1');

        // Initial state: dine-in metadata not set or enabled -> backward compatible
        $this->getJson("/api/v1/storefront/table-test-restaurant/table/validate?table=1&table_token={$token}")
            ->assertOk()
            ->assertJsonPath('data.valid', true);

        // 1. Create an order with idempotency key while dine-in is enabled
        $idempotencyKey = 'idem-dine-in-test-'.Str::uuid();
        $initialRes = $this->postOrder(['idempotency_key' => $idempotencyKey])
            ->assertStatus(201);
        $orderId = $initialRes->json('data.id');
        $sessionToken = $initialRes->json('data.tableSession.token');
        $trackingToken = $initialRes->json('data.trackingToken');
        $this->assertNotEmpty($sessionToken);
        $this->assertNotEmpty($trackingToken);
        $initialOrderCount = RestaurantOrder::count();

        // 2. Disable dine-in in business metadata
        $meta = $this->business->metadata ?? [];
        $meta['dine_in_enabled'] = false;
        $this->business->update(['metadata' => $meta]);

        // A. Invalid QR token still returns 422 INVALID_TABLE_QR (preserves HMAC rules first)
        $this->getJson('/api/v1/storefront/table-test-restaurant/table/validate?table=1&table_token=invalidtoken00000000000000000000000000000000000000000000000000000000')
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'INVALID_TABLE_QR');

        // B. Valid QR token entry is rejected with 403 DINE_IN_DISABLED
        $this->getJson("/api/v1/storefront/table-test-restaurant/table/validate?table=1&table_token={$token}")
            ->assertStatus(403)
            ->assertJsonPath('error.code', 'DINE_IN_DISABLED');

        // C. Existing authorized table visit can still view earlier orders and bill without credentials erased
        $hubRes = $this->withHeader('X-Table-Session-Token', $sessionToken)
            ->getJson('/api/v1/storefront/table-test-restaurant/table/session?table_number=1')
            ->assertOk();
        $this->assertSame('1', $hubRes->json('data.session.tableNumber'));
        $this->assertCount(1, $hubRes->json('data.orders'));
        $this->assertSame($orderId, $hubRes->json('data.orders.0.id'));

        // D. Existing order tracking remains accessible
        $this->withHeader('X-Order-Tracking-Token', $trackingToken)
            ->getJson("/api/v1/storefront/orders/{$orderId}/status")
            ->assertOk()
            ->assertJsonPath('data.status', 'new');

        // E. Genuinely NEW dine-in order creation is rejected with 403 DINE_IN_DISABLED
        $this->postOrder(['table_token' => $token])
            ->assertStatus(403)
            ->assertJsonPath('error.code', 'DINE_IN_DISABLED');
        $this->assertSame($initialOrderCount, RestaurantOrder::count());

        // F. New supplemental order on active session is also rejected with 403 DINE_IN_DISABLED
        $this->postOrder([], ['X-Table-Session-Token' => $sessionToken])
            ->assertStatus(403)
            ->assertJsonPath('error.code', 'DINE_IN_DISABLED');
        $this->assertSame($initialOrderCount, RestaurantOrder::count());

        // G. Retry of existing order retains original idempotent response (200 OK)
        $retryRes = $this->postOrder(['idempotency_key' => $idempotencyKey])
            ->assertStatus(200)
            ->assertJsonPath('data.id', $orderId);
        $this->assertSame($initialOrderCount, RestaurantOrder::count());

        // H. Re-enabling dine-in restores normal QR ordering and entry
        $meta['dine_in_enabled'] = true;
        $this->business->update(['metadata' => $meta]);

        $this->getJson("/api/v1/storefront/table-test-restaurant/table/validate?table=1&table_token={$token}")
            ->assertOk()
            ->assertJsonPath('data.valid', true);

        $this->postOrder(['table_token' => $token])
            ->assertStatus(201);
        $this->assertSame($initialOrderCount + 1, RestaurantOrder::count());
    }

    public function test_variant_required_item_rejects_missing_variant_without_creating_order(): void
    {
        MenuItemVariant::create([
            'business_id' => $this->business->id,
            'item_id' => $this->item->id,
            'name' => 'Large',
            'price_override' => 750,
        ]);

        $before = $this->counts();
        $this->postOrder(['items' => [['menu_item_id' => $this->item->id, 'quantity' => 1]]])
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'CART_CHANGED');
        $this->assertSame($before, $this->counts());
    }

    public function test_variant_must_belong_to_selected_item_and_stale_variant_creates_no_order(): void
    {
        $otherItem = MenuItem::create([
            'business_id' => $this->business->id,
            'category_id' => $this->item->category_id,
            'name' => 'Other Burger',
            'price' => 600,
            'is_available' => true,
        ]);
        $otherVariant = MenuItemVariant::create([
            'business_id' => $this->business->id,
            'item_id' => $otherItem->id,
            'name' => 'Large',
            'price_override' => 850,
        ]);

        $beforeWrongVariant = $this->counts();
        $this->postOrder([
            'items' => [['menu_item_id' => $this->item->id, 'variant_id' => $otherVariant->id, 'quantity' => 1]],
        ])->assertStatus(409)->assertJsonPath('error.code', 'CART_CHANGED');
        $this->assertSame($beforeWrongVariant, $this->counts());

        $otherVariant->delete();
        $this->postOrder([
            'items' => [['menu_item_id' => $otherItem->id, 'variant_id' => $otherVariant->id, 'quantity' => 1]],
        ])->assertStatus(409)->assertJsonPath('error.code', 'CART_CHANGED');
        $this->assertSame($beforeWrongVariant, $this->counts());
    }

    public function test_applicable_add_on_is_priced_and_snapshotted_from_server_data(): void
    {
        $variant = MenuItemVariant::create([
            'business_id' => $this->business->id,
            'item_id' => $this->item->id,
            'name' => 'Large',
            'price_override' => 750,
        ]);
        $addOn = MenuItemAddOn::create([
            'business_id' => $this->business->id,
            'item_id' => $this->item->id,
            'name' => 'Extra Cheese',
            'price' => 75,
            'is_available' => true,
        ]);

        $this->getJson("/api/v1/storefront/{$this->business->slug}/menu")
            ->assertOk()
            ->assertJsonPath('data.products.0.addOns.0.id', $addOn->id)
            ->assertJsonPath('data.products.0.addOns.0.name', 'Extra Cheese')
            ->assertJsonPath('data.products.0.addOns.0.price', 75);

        $response = $this->postOrder([
            'items' => [[
                'menu_item_id' => $this->item->id,
                'variant_id' => $variant->id,
                'quantity' => 2,
                'add_on_ids' => [$addOn->id],
            ]],
            'idempotency_key' => 'addon-valid-001',
        ])->assertCreated();

        $response->assertJsonPath('data.total', 1650)
            ->assertJsonPath('data.items.0.variant', 'Large')
            ->assertJsonPath('data.items.0.addOns.0.id', $addOn->id)
            ->assertJsonPath('data.items.0.addOns.0.name', 'Extra Cheese')
            ->assertJsonPath('data.items.0.addOns.0.price', 75);
    }

    public function test_deal_returns_real_components_and_snapshots_authoritative_deal_data(): void
    {
        $deal = MenuDeal::create([
            'business_id' => $this->business->id,
            'name' => 'Burger Combo',
            'price' => 800,
            'is_available' => true,
        ]);
        MenuDealItem::create([
            'menu_deal_id' => $deal->id,
            'menu_item_id' => $this->item->id,
            'quantity' => 2,
        ]);

        $this->getJson("/api/v1/storefront/{$this->business->slug}/menu")
            ->assertOk()
            ->assertJsonPath('data.deals.0.title', 'Burger Combo')
            ->assertJsonPath('data.deals.0.products.0.name', 'Test Burger')
            ->assertJsonPath('data.deals.0.products.0.quantity', 2);

        $response = $this->postOrder([
            'items' => [['menu_deal_id' => $deal->id, 'quantity' => 1]],
            'idempotency_key' => 'deal-valid-001',
        ])->assertCreated();

        $response->assertJsonPath('data.total', 800)
            ->assertJsonPath('data.items.0.dealComponents.0.item_name', 'Test Burger')
            ->assertJsonPath('data.items.0.dealComponents.0.quantity', 2);
        $this->assertSame('Test Burger', RestaurantOrderItem::latest('created_at')->firstOrFail()->deal_snapshot['items'][0]['item_name']);
    }

    public function test_stale_deal_component_is_rejected_without_partial_order(): void
    {
        $deal = MenuDeal::create([
            'business_id' => $this->business->id,
            'name' => 'Stale Combo',
            'price' => 900,
            'is_available' => true,
        ]);
        $dealItem = MenuDealItem::create([
            'menu_deal_id' => $deal->id,
            'menu_item_id' => $this->item->id,
            'quantity' => 1,
        ]);

        $this->item->update(['is_available' => false]);
        $before = $this->counts();
        $this->postOrder([
            'items' => [['menu_deal_id' => $deal->id, 'quantity' => 1]],
        ])->assertStatus(409)
            ->assertJsonPath('error.code', 'CART_CHANGED')
            ->assertJsonPath('error.message', 'One or more items changed since you opened the menu. Please review your cart.');
        $this->assertSame($before, $this->counts());

        $foreignBusiness = Business::create([
            'name' => 'Foreign Deal Restaurant',
            'slug' => 'foreign-deal-restaurant',
            'type' => 'restaurant',
            'is_active' => true,
            'plan' => 'Business',
        ]);
        $foreignCategory = MenuCategory::create([
            'business_id' => $foreignBusiness->id,
            'name' => 'Foreign Menu',
        ]);
        $foreignItem = MenuItem::create([
            'business_id' => $foreignBusiness->id,
            'category_id' => $foreignCategory->id,
            'name' => 'Foreign Burger',
            'price' => 700,
            'is_available' => true,
        ]);
        MenuDealItem::create([
            'menu_deal_id' => $deal->id,
            'menu_item_id' => $foreignItem->id,
            'quantity' => 1,
        ]);
        $this->postOrder([
            'items' => [['menu_deal_id' => $deal->id, 'quantity' => 1]],
        ])->assertStatus(409)->assertJsonPath('error.code', 'CART_CHANGED');
        $this->assertSame($before, $this->counts());

        $this->item->update(['is_available' => true]);
        $dealItem->delete();
        $this->postOrder([
            'items' => [['menu_deal_id' => $deal->id, 'quantity' => 1]],
        ])->assertStatus(409)->assertJsonPath('error.code', 'CART_CHANGED');
        $this->assertSame($before, $this->counts());
    }

    public function test_invalid_stale_wrong_product_and_duplicate_add_ons_are_rejected_without_orders(): void
    {
        $otherItem = MenuItem::create([
            'business_id' => $this->business->id,
            'category_id' => $this->item->category_id,
            'name' => 'Other Burger',
            'price' => 600,
            'is_available' => true,
        ]);
        $addOn = MenuItemAddOn::create([
            'business_id' => $this->business->id,
            'item_id' => $otherItem->id,
            'name' => 'Other Sauce',
            'price' => 40,
            'is_available' => true,
        ]);

        $before = $this->counts();
        $this->postOrder([
            'items' => [['menu_item_id' => $this->item->id, 'quantity' => 1, 'add_on_ids' => [$addOn->id]]],
        ])->assertStatus(409)->assertJsonPath('error.code', 'CART_CHANGED');
        $this->assertSame($before, $this->counts());

        $foreignBusiness = Business::create([
            'name' => 'Foreign Add-on Restaurant',
            'slug' => 'foreign-addon-restaurant',
            'type' => 'restaurant',
            'is_active' => true,
            'plan' => 'Business',
        ]);
        $foreignCategory = MenuCategory::create([
            'business_id' => $foreignBusiness->id,
            'name' => 'Foreign Menu',
        ]);
        $foreignItem = MenuItem::create([
            'business_id' => $foreignBusiness->id,
            'category_id' => $foreignCategory->id,
            'name' => 'Foreign Item',
            'price' => 700,
            'is_available' => true,
        ]);
        $foreignAddOn = MenuItemAddOn::create([
            'business_id' => $foreignBusiness->id,
            'item_id' => $foreignItem->id,
            'name' => 'Foreign Sauce',
            'price' => 30,
            'is_available' => true,
        ]);

        $this->postOrder([
            'items' => [['menu_item_id' => $this->item->id, 'quantity' => 1, 'add_on_ids' => [$foreignAddOn->id]]],
        ])->assertStatus(409)->assertJsonPath('error.code', 'CART_CHANGED');
        $this->assertSame($before, $this->counts());

        $this->postOrder([
            'items' => [['menu_item_id' => $otherItem->id, 'quantity' => 1, 'add_on_ids' => [$addOn->id, $addOn->id]]],
        ])->assertStatus(409)->assertJsonPath('error.code', 'CART_CHANGED');
        $this->assertSame($before, $this->counts());

        $addOn->update(['is_available' => false]);
        $this->postOrder([
            'items' => [['menu_item_id' => $otherItem->id, 'quantity' => 1, 'add_on_ids' => [$addOn->id]]],
        ])->assertStatus(409)
            ->assertJsonPath('error.code', 'CART_CHANGED')
            ->assertJsonPath('error.message', 'One or more items changed since you opened the menu. Please review your cart.');
        $this->assertSame($before, $this->counts());
    }

    public function test_stale_item_and_authoritative_price_return_canonical_cart_changed_without_side_effects(): void
    {
        $before = $this->counts();
        $this->item->update(['is_available' => false]);

        $this->postOrder()->assertStatus(409)
            ->assertJsonPath('error.code', 'CART_CHANGED')
            ->assertJsonPath('error.message', 'One or more items changed since you opened the menu. Please review your cart.');
        $this->assertSame($before, $this->counts());

        $this->item->update(['is_available' => true, 'price' => 600]);
        $this->postOrder(['items' => [[
            'menu_item_id' => $this->item->id,
            'quantity' => 1,
            'expected_unit_price' => 500,
        ]]])->assertStatus(409)->assertJsonPath('error.code', 'CART_CHANGED');
        $this->assertSame($before, $this->counts());
    }

    public function test_order_is_revalidated_when_entitlement_is_removed_after_qr_validation(): void
    {
        $token = $this->settingsToken('1', $this->owner);
        $this->getJson("/api/v1/storefront/table-test-restaurant/table/validate?table=1&table_token={$token}")
            ->assertOk();
        $this->business->setFeatureOverride('table_ordering', false, 'disabled after entry');

        $before = $this->counts();
        $this->postOrder(['table_token' => $token])
            ->assertStatus(403)
            ->assertJsonPath('error.code', 'TABLE_ORDERING_UNAVAILABLE');
        $this->assertSame($before, $this->counts());
    }

    public function test_order_is_revalidated_when_force_off_is_applied_after_qr_validation(): void
    {
        $token = $this->settingsToken('1', $this->owner);
        $this->getJson("/api/v1/storefront/table-test-restaurant/table/validate?table=1&table_token={$token}")
            ->assertOk();
        $this->business->setFeatureOverride('table_ordering', false, 'force off after entry');

        $before = $this->counts();
        $this->postOrder(['table_token' => $token])
            ->assertStatus(403)
            ->assertJsonPath('error.code', 'TABLE_ORDERING_UNAVAILABLE');
        $this->assertSame($before, $this->counts());
    }

    public function test_order_is_revalidated_when_restaurant_toggle_is_disabled_after_qr_validation(): void
    {
        $token = $this->settingsToken('1', $this->owner);
        $this->getJson("/api/v1/storefront/table-test-restaurant/table/validate?table=1&table_token={$token}")
            ->assertOk();
        $this->updateTableSettings(['enabled' => false]);

        $before = $this->counts();
        $this->postOrder(['table_token' => $token])
            ->assertStatus(403)
            ->assertJsonPath('error.code', 'TABLE_ORDERING_DISABLED');
        $this->assertSame($before, $this->counts());
    }

    public function test_each_business_qr_uses_its_own_storefront_host(): void
    {
        $otherBusiness = Business::create([
            'name' => 'Second QR Restaurant',
            'slug' => 'second-qr-restaurant',
            'type' => 'restaurant',
            'is_active' => true,
            'plan' => 'Business',
            'metadata' => ['table_ordering' => ['enabled' => true, 'tables' => ['7']]],
        ]);
        $otherOwner = User::factory()->create();
        BusinessMember::create([
            'business_id' => $otherBusiness->id,
            'user_id' => $otherOwner->id,
            'role' => 'owner',
            'is_active' => true,
        ]);

        $firstUrl = $this->actingAsMember($this->owner)
            ->getJson('/api/v1/table-ordering/settings')
            ->json('data.tables.0.url');
        $secondUrl = $this->actingAsMember($otherOwner, $otherBusiness)
            ->getJson('/api/v1/table-ordering/settings')
            ->json('data.tables.0.url');

        $this->assertSame('table-test-restaurant.orderpilot.pk', parse_url($firstUrl, PHP_URL_HOST));
        $this->assertSame('second-qr-restaurant.orderpilot.pk', parse_url($secondUrl, PHP_URL_HOST));
        $this->assertNotSame(parse_url($firstUrl, PHP_URL_HOST), parse_url($secondUrl, PHP_URL_HOST));
    }

    public function test_qr_query_values_are_encoded_and_invalid_storefront_slug_fails_safely(): void
    {
        $this->updateTableSettings(['tables' => ['Rooftop_5']]);
        $url = $this->actingAsMember($this->owner)
            ->getJson('/api/v1/table-ordering/settings')
            ->json('data.tables.0.url');

        $query = parse_url($url, PHP_URL_QUERY);
        parse_str($query, $params);
        $this->assertSame('Rooftop_5', $params['table']);
        $this->assertArrayHasKey('table_token', $params);
        $this->assertArrayNotHasKey('token', $params);
        $this->assertStringContainsString('table=Rooftop_5', $url);

        $this->business->update(['slug' => 'invalid slug']);
        $this->actingAsMember($this->owner)
            ->getJson('/api/v1/table-ordering/settings')
            ->assertStatus(503)
            ->assertJsonPath('error.code', 'STOREFRONT_URL_UNAVAILABLE');

        $this->business->update(['slug' => 'table-test-restaurant']);
        config(['storefront.base_domain' => 'api.orderpilot.pk']);
        $this->actingAsMember($this->owner)
            ->getJson('/api/v1/table-ordering/settings')
            ->assertStatus(503)
            ->assertJsonPath('error.code', 'STOREFRONT_URL_UNAVAILABLE');
    }

    public function test_table_identifier_contract_accepts_safe_values_and_binds_tokens_exactly(): void
    {
        $response = $this->actingAsMember($this->owner)
            ->putJson('/api/v1/table-ordering/settings', [
                'enabled' => true,
                'tables' => ['1', '12', 'A1', 'VIP-1', 'Rooftop_5'],
                'confirm_table_removal' => true,
            ])
            ->assertOk();

        $this->assertSame(['1', '12', 'A1', 'VIP-1', 'Rooftop_5'], array_column($response->json('data.tables'), 'number'));
        $vip = collect($response->json('data.tables'))->firstWhere('number', 'VIP-1');
        $this->assertNotEmpty($vip['tableToken']);

        $this->getJson('/api/v1/storefront/table-test-restaurant/table/validate?table=VIP-1&table_token='.$vip['tableToken'])
            ->assertOk()
            ->assertJsonPath('data.table', 'VIP-1');
        $this->getJson('/api/v1/storefront/table-test-restaurant/table/validate?table=vip-1&table_token='.$vip['tableToken'])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'INVALID_TABLE_QR');
    }

    public function test_table_identifier_contract_rejects_unsafe_values_and_duplicates(): void
    {
        foreach (['', 'Table 12', 'VIP&1', 'A?1', 'Desk#5', '12/3', '12\\3', '../12', '<script>', str_repeat('A', 17)] as $invalid) {
            $this->actingAsMember($this->owner)
                ->putJson('/api/v1/table-ordering/settings', [
                    'enabled' => true,
                    'tables' => [$invalid],
                ])
                ->assertStatus(422);
        }

        $this->actingAsMember($this->owner)
            ->putJson('/api/v1/table-ordering/settings', [
                'enabled' => true,
                'tables' => ['A1', 'A1'],
            ])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'DUPLICATE_TABLE_IDENTIFIER');

        $this->assertSame(['1', '2'], $this->business->fresh()->metadata['table_ordering']['tables']);
    }

    public function test_invalid_table_configuration_never_generates_an_active_qr(): void
    {
        $this->business->update([
            'metadata' => array_replace_recursive($this->business->metadata, [
                'table_ordering' => ['tables' => ['Desk#5']],
            ]),
        ]);

        $this->actingAsMember($this->owner)
            ->getJson('/api/v1/table-ordering/settings')
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'INVALID_TABLE_CONFIGURATION');
    }

    public function test_settings_reject_malformed_boolean_and_table_values(): void
    {
        $this->actingAsMember($this->owner)
            ->putJson('/api/v1/table-ordering/settings', [
                'enabled' => 'yes',
                'tables' => [123],
                'require_customer_name' => 'yes',
                'require_customer_phone' => 123,
            ])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'VALIDATION_ERROR');

        $this->business->refresh();
        $this->assertTrue($this->business->metadata['table_ordering']['enabled']);
        $this->assertSame(['1', '2'], $this->business->metadata['table_ordering']['tables']);
    }

    public function test_table_save_preserves_auto_confirm_false_and_hidden_settings(): void
    {
        $this->business->update([
            'metadata' => array_replace_recursive($this->business->metadata, [
                'table_ordering' => [
                    'auto_confirm' => false,
                    'require_customer_name' => true,
                    'require_customer_phone' => true,
                    'hidden_mvp_setting' => 'preserve-me',
                ],
            ]),
        ]);

        $this->actingAsMember($this->owner)
            ->putJson('/api/v1/table-ordering/settings', [
                'enabled' => true,
                'tables' => ['1', '2', '3'],
            ])
            ->assertOk()
            ->assertJsonPath('data.auto_confirm', false)
            ->assertJsonPath('data.require_customer_name', true)
            ->assertJsonPath('data.require_customer_phone', true);

        $settings = $this->business->fresh()->metadata['table_ordering'];
        $this->assertFalse($settings['auto_confirm']);
        $this->assertSame('preserve-me', $settings['hidden_mvp_setting']);
    }

    public function test_table_save_preserves_authoritative_auto_confirm_true(): void
    {
        $this->business->update([
            'metadata' => array_replace_recursive($this->business->metadata, [
                'table_ordering' => ['auto_confirm' => true],
            ]),
        ]);

        $this->actingAsMember($this->owner)
            ->putJson('/api/v1/table-ordering/settings', [
                'enabled' => true,
                'tables' => ['1'],
                'confirm_table_removal' => true,
            ])
            ->assertOk()
            ->assertJsonPath('data.auto_confirm', true);

        $this->assertTrue((bool) $this->business->fresh()->metadata['table_ordering']['auto_confirm']);
    }

    public function test_require_customer_flags_cannot_be_disabled_for_table_ordering(): void
    {
        $this->updateTableSettings([
            'require_customer_name' => true,
            'require_customer_phone' => true,
        ]);

        $settings = $this->business->fresh()->metadata['table_ordering'];
        $this->assertTrue($settings['require_customer_name']);
        $this->assertTrue($settings['require_customer_phone']);
        $this->postOrder(['customer_name' => null])->assertStatus(422)->assertJsonPath('error.code', 'CUSTOMER_NAME_REQUIRED');
    }

    public function test_manager_can_rotate_one_table_and_old_token_is_rejected(): void
    {
        $oldToken = $this->settingsToken('1', $this->manager);

        $rotation = $this->actingAsMember($this->manager)
            ->postJson('/api/v1/table-ordering/tables/1/rotate-token')
            ->assertOk();
        $newToken = $rotation->json('data.tableToken');

        $this->assertNotSame($oldToken, $newToken);
        $this->assertSame($newToken, $this->settingsToken('1', $this->manager));

        $before = $this->counts();
        $this->postOrder(['table_token' => $oldToken])
            ->assertStatus(403)
            ->assertJsonPath('error.code', 'INVALID_TOKEN');
        $this->assertSame($before, $this->counts());

        $this->postOrder(['table_token' => $newToken])->assertCreated();
    }

    public function test_owner_can_rotate_and_operator_cannot(): void
    {
        $this->actingAsMember($this->owner)
            ->postJson('/api/v1/table-ordering/tables/1/rotate-token')
            ->assertOk();

        $this->actingAsMember($this->operator)
            ->postJson('/api/v1/table-ordering/tables/1/rotate-token')
            ->assertStatus(403)
            ->assertJsonPath('error.code', 'FORBIDDEN_ACTION');
    }

    public function test_rotating_one_table_does_not_invalidate_another_table(): void
    {
        $tableTwoToken = $this->settingsToken('2', $this->owner);

        $this->actingAsMember($this->owner)
            ->postJson('/api/v1/table-ordering/tables/1/rotate-token')
            ->assertOk();

        $this->postOrder([
            'table_number' => '2',
            'table_token' => $tableTwoToken,
            'idempotency_key' => 'table-two-after-rotation',
        ])->assertCreated();
    }

    public function test_removed_or_disabled_table_rejects_old_token_without_side_effects(): void
    {
        $oldToken = $this->settingsToken('1', $this->owner);
        $this->updateTableSettings(['tables' => ['2']]);
        $before = $this->counts();

        $this->postOrder(['table_token' => $oldToken])
            ->assertStatus(400)
            ->assertJsonPath('error.code', 'INVALID_TABLE');
        $this->assertSame($before, $this->counts());

        $this->updateTableSettings(['tables' => ['1', '2'], 'enabled' => false]);
        $this->postOrder(['table_token' => $oldToken])
            ->assertStatus(403)
            ->assertJsonPath('error.code', 'TABLE_ORDERING_DISABLED');
        $this->assertSame($before, $this->counts());
    }

    public function test_rotating_token_preserves_existing_order_history(): void
    {
        $token = $this->settingsToken('1', $this->owner);
        $created = $this->postOrder([
            'table_token' => $token,
            'idempotency_key' => 'history-before-rotation',
        ])->assertCreated();
        $order = RestaurantOrder::findOrFail($created->json('data.id'));
        $snapshot = $order->only(['order_number', 'status', 'table_number', 'total', 'customer_id']);

        $this->actingAsMember($this->owner)
            ->postJson('/api/v1/table-ordering/tables/1/rotate-token')
            ->assertOk();

        $this->assertSame($snapshot, RestaurantOrder::findOrFail($order->id)->only(array_keys($snapshot)));
    }

    public function test_pre_versioned_deterministic_token_is_rejected_after_hard_cutover(): void
    {
        $legacyToken = hash_hmac(
            'sha256',
            "{$this->business->id}|table_1",
            config('app.key')
        );

        $this->postOrder(['table_token' => $legacyToken])
            ->assertStatus(403)
            ->assertJsonPath('error.code', 'INVALID_TOKEN');
    }

    public function test_public_order_status_requires_the_order_tracking_token(): void
    {
        $created = $this->postOrder()->assertCreated();
        $orderId = $created->json('data.id');
        $trackingToken = $created->json('data.trackingToken');

        $this->getJson("/api/v1/storefront/orders/{$orderId}/status")
            ->assertNotFound();
        $this->getJson("/api/v1/storefront/orders/{$orderId}/status?tracking_token=wrong")
            ->assertNotFound();

        $this->getJson("/api/v1/storefront/orders/{$orderId}/status", [
            'X-Order-Tracking-Token' => $trackingToken,
        ])->assertOk()
            ->assertJsonPath('data.orderNumber', $created->json('data.orderNumber'))
            ->assertJsonMissingPath('data.id')
            ->assertJsonMissingPath('data.paymentMethod');

        $this->getJson("/api/v1/storefront/orders/{$orderId}/status?table_token=ignored&tracking_token={$trackingToken}")
            ->assertNotFound();
    }

    public function test_tracking_token_is_random_and_bound_to_one_order(): void
    {
        $first = $this->postOrder()->assertCreated();
        $second = $this->postOrder([
            'table_number' => '2',
            'table_token' => TableToken::generate($this->business->id, '2'),
        ])->assertCreated();
        $firstToken = $first->json('data.trackingToken');

        $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $firstToken);
        $this->assertNotSame($first->json('data.id'), $firstToken);

        $this->getJson('/api/v1/storefront/orders/'.$second->json('data.id').'/status', [
            'X-Order-Tracking-Token' => $firstToken,
        ])->assertNotFound();
    }

    public function test_idempotent_retry_keeps_the_original_tracking_capability(): void
    {
        $first = $this->postOrder(['idempotency_key' => 'tracking-retry'])->assertCreated();
        $second = $this->postOrder(['idempotency_key' => 'tracking-retry'])->assertOk();

        $this->assertSame($first->json('data.id'), $second->json('data.id'));
        $this->assertSame($first->json('data.trackingToken'), $second->json('data.trackingToken'));

        $this->getJson('/api/v1/storefront/orders/'.$first->json('data.id').'/status', [
            'X-Order-Tracking-Token' => $second->json('data.trackingToken'),
        ])->assertOk();
    }

    public function test_tracking_survives_table_token_rotation_and_order_completion(): void
    {
        $created = $this->postOrder()->assertCreated();
        $order = RestaurantOrder::findOrFail($created->json('data.id'));

        $this->actingAsMember($this->owner)
            ->postJson('/api/v1/table-ordering/tables/1/rotate-token')
            ->assertOk();

        $order->update(['status' => 'completed']);

        $this->getJson('/api/v1/storefront/orders/'.$order->id.'/status', [
            'X-Order-Tracking-Token' => $created->json('data.trackingToken'),
        ])->assertOk()->assertJsonPath('data.status', 'completed');
    }

    public function test_public_tracking_returns_cancelled_as_a_distinct_terminal_status(): void
    {
        $created = $this->postOrder()->assertCreated();
        $order = RestaurantOrder::findOrFail($created->json('data.id'));
        $order->update(['status' => 'cancelled']);

        $this->getJson('/api/v1/storefront/orders/'.$order->id.'/status', [
            'X-Order-Tracking-Token' => $created->json('data.trackingToken'),
        ])->assertOk()->assertJsonPath('data.status', 'cancelled');
    }

    public function test_valid_tracking_rate_limit_is_scoped_to_ip_and_hashed_credential(): void
    {
        $first = $this->postOrder(['idempotency_key' => 'tracking-rate-first'])->assertCreated();
        $second = $this->postOrder(['idempotency_key' => 'tracking-rate-second'], ['X-Table-Session-Token' => $first->json('data.tableSession.token')])->assertCreated();
        $firstId = $first->json('data.id');
        $firstToken = $first->json('data.trackingToken');
        $secondId = $second->json('data.id');
        $secondToken = $second->json('data.trackingToken');

        $ip = '127.0.0.1';
        $firstKey = ThrottlePublicOrderTracking::validKey($ip, hash('sha256', $firstToken));
        $secondKey = ThrottlePublicOrderTracking::validKey($ip, hash('sha256', $secondToken));
        RateLimiter::clear($firstKey);
        RateLimiter::clear($secondKey);

        for ($attempt = 0; $attempt < 60; $attempt++) {
            $this->getJson("/api/v1/storefront/orders/{$firstId}/status", ['X-Order-Tracking-Token' => $firstToken])
                ->assertOk();
        }

        $this->getJson("/api/v1/storefront/orders/{$firstId}/status", ['X-Order-Tracking-Token' => $firstToken])
            ->assertStatus(429);
        $this->getJson("/api/v1/storefront/orders/{$secondId}/status", ['X-Order-Tracking-Token' => $secondToken])
            ->assertOk();

        $this->assertStringNotContainsString($firstToken, $firstKey);
        $this->assertNotSame($firstKey, $secondKey);
        $this->assertNotSame($firstKey, ThrottlePublicOrderTracking::validKey('198.51.100.20', hash('sha256', $firstToken)));
        $this->assertSame('new', $this->getJson("/api/v1/storefront/orders/{$secondId}/status", ['X-Order-Tracking-Token' => $secondToken])->json('data.status'));
    }

    public function test_invalid_tracking_token_rotation_remains_ip_rate_limited(): void
    {
        $created = $this->postOrder(['idempotency_key' => 'tracking-rate-invalid'])->assertCreated();
        $orderId = $created->json('data.id');

        for ($attempt = 0; $attempt < 30; $attempt++) {
            $this->getJson("/api/v1/storefront/orders/{$orderId}/status", ['X-Order-Tracking-Token' => "fake-token-{$attempt}"])
                ->assertNotFound();
        }

        $this->getJson("/api/v1/storefront/orders/{$orderId}/status", ['X-Order-Tracking-Token' => 'fake-token-final'])
            ->assertStatus(429);
        $this->assertSame('new', RestaurantOrder::findOrFail($orderId)->status);
    }

    public function test_dine_in_cash_settlement_is_authoritative_idempotent_and_role_protected(): void
    {
        $created = $this->postOrder(['idempotency_key' => 'cash-settlement-001'])->assertCreated();
        $order = RestaurantOrder::findOrFail($created->json('data.id'));
        $this->assertSame('cod', $order->payment_method);
        $this->assertSame('pending', $order->payment_status);

        $this->postJson('/api/v1/restaurant/orders/'.$order->id.'/settle-cash')
            ->assertUnauthorized();

        $settled = $this->actingAsMember($this->owner)
            ->postJson('/api/v1/restaurant/orders/'.$order->id.'/settle-cash', ['amount' => 1])
            ->assertOk();
        $settled->assertJsonPath('data.paymentStatus', 'paid');
        $order->refresh();
        $verifiedAt = $order->payment_verified_at?->toISOString();
        $this->assertSame(500.0, (float) $order->total);
        $this->assertNotNull($verifiedAt);

        $this->actingAsMember($this->owner)
            ->postJson('/api/v1/restaurant/orders/'.$order->id.'/settle-cash')
            ->assertOk()
            ->assertJsonPath('data.paymentStatus', 'paid');
        $this->assertSame($verifiedAt, $order->fresh()->payment_verified_at?->toISOString());

        $otherBusiness = Business::create([
            'name' => 'Other Settlement Restaurant',
            'slug' => 'other-settlement-restaurant',
            'type' => 'restaurant',
            'is_active' => true,
            'plan' => 'Business',
        ]);
        $otherOwner = User::factory()->create();
        BusinessMember::create([
            'business_id' => $otherBusiness->id,
            'user_id' => $otherOwner->id,
            'role' => 'owner',
            'is_active' => true,
        ]);
        $this->actingAsMember($otherOwner, $otherBusiness)
            ->postJson('/api/v1/restaurant/orders/'.$order->id.'/settle-cash')
            ->assertNotFound();
    }

    public function test_dine_in_cash_completes_when_served_before_payment_then_settles_and_cancelled_cannot_settle(): void
    {
        $created = $this->postOrder(['idempotency_key' => 'cash-settlement-002'])->assertCreated();
        $orderId = $created->json('data.id');

        $this->actingAsMember($this->owner)->patchJson('/api/v1/restaurant/orders/'.$orderId.'/status', ['status' => 'confirmed'])->assertOk();
        $this->actingAsMember($this->owner)->patchJson('/api/v1/restaurant/orders/'.$orderId.'/status', ['status' => 'preparing'])->assertOk();
        $this->actingAsMember($this->owner)->patchJson('/api/v1/restaurant/orders/'.$orderId.'/status', ['status' => 'ready'])->assertOk();
        $this->actingAsMember($this->owner)
            ->patchJson('/api/v1/restaurant/orders/'.$orderId.'/status', ['status' => 'completed'])
            ->assertOk()
            ->assertJsonPath('data.status', 'completed')
            ->assertJsonPath('data.paymentStatus', 'pending');

        // The cash is collected afterwards (end of the visit): settle-cash still works on the completed order.
        $this->actingAsMember($this->owner)
            ->postJson('/api/v1/restaurant/orders/'.$orderId.'/settle-cash')
            ->assertOk()
            ->assertJsonPath('data.status', 'completed')
            ->assertJsonPath('data.paymentStatus', 'paid');

        $cancelled = $this->postOrder(
            ['idempotency_key' => 'cash-settlement-003'],
            ['X-Table-Session-Token' => $created->json('data.tableSession.token')]
        )->assertCreated();
        $cancelledId = $cancelled->json('data.id');
        $this->actingAsMember($this->owner)->patchJson('/api/v1/restaurant/orders/'.$cancelledId.'/status', ['status' => 'cancelled', 'reason' => 'Customer left table'])->assertOk();
        $this->actingAsMember($this->owner)
            ->postJson('/api/v1/restaurant/orders/'.$cancelledId.'/settle-cash')
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'CASH_SETTLEMENT_NOT_ALLOWED');
        $this->assertSame('pending', RestaurantOrder::findOrFail($cancelledId)->payment_status);
    }

    public function test_unpaid_non_dine_in_cod_completion_rule_is_preserved(): void
    {
        $customer = Customer::create([
            'business_id' => $this->business->id,
            'name' => 'Delivery Customer',
            'phone' => '+923001234599',
        ]);
        $order = RestaurantOrder::create([
            'business_id' => $this->business->id,
            'customer_id' => $customer->id,
            'order_number' => 'DELIVERY-COD-001',
            'status' => 'ready',
            'fulfillment_type' => 'delivery',
            'subtotal' => 500,
            'total' => 500,
            'payment_method' => 'cod',
            'payment_status' => 'pending',
            'placed_at' => now(),
        ]);

        RestaurantOrderStateMachine::assertCanAdvanceStatus($order, 'completed');
        $this->assertTrue(true);
    }

    public function test_legacy_order_without_tracking_hash_is_not_publicly_exposed(): void
    {
        $created = $this->postOrder()->assertCreated();
        $order = RestaurantOrder::findOrFail($created->json('data.id'));
        $order->update(['tracking_token_hash' => null]);

        $this->getJson('/api/v1/storefront/orders/'.$order->id.'/status', [
            'X-Order-Tracking-Token' => $created->json('data.trackingToken'),
        ])->assertNotFound();
    }

    public function test_idempotent_retry_returns_the_original_order_without_duplicate_side_effects(): void
    {
        $payload = ['idempotency_key' => 'table-retry-001', 'customer_name' => 'First Customer'];

        $first = $this->postOrder($payload)->assertCreated();
        $firstId = $first->json('data.id');
        $beforeRetry = $this->counts();

        $retry = $this->postOrder(array_merge($payload, [
            'customer_name' => 'Different Payload',
            'items' => [[
                'menu_item_id' => $this->item->id,
                'quantity' => 10,
            ]],
        ]));

        $retry->assertOk()->assertJsonPath('data.id', $firstId);
        $this->assertSame($beforeRetry, $this->counts());
    }

    public function test_idempotency_key_is_scoped_to_the_business(): void
    {
        $this->postOrder(['idempotency_key' => 'shared-tenant-key'])->assertCreated();

        $otherBusiness = Business::create([
            'name' => 'Second Table Restaurant',
            'slug' => 'second-table-restaurant',
            'type' => 'restaurant',
            'is_active' => true,
            'plan' => 'Business',
            'metadata' => [
                'table_ordering' => [
                    'enabled' => true,
                    'tables' => ['1'],
                ],
            ],
        ]);
        $category = MenuCategory::create(['business_id' => $otherBusiness->id, 'name' => 'Menu']);
        $item = MenuItem::create([
            'business_id' => $otherBusiness->id,
            'category_id' => $category->id,
            'name' => 'Second Burger',
            'price' => 600,
            'is_available' => true,
        ]);

        $this->postJson('/api/v1/storefront/second-table-restaurant/orders', [
            'table_number' => '1',
            'table_token' => TableToken::generate($otherBusiness->id, '1'),
            'customer_name' => 'Second Customer',
            'customer_phone' => '03001234567',
            'idempotency_key' => 'shared-tenant-key',
            'items' => [['menu_item_id' => $item->id, 'quantity' => 1]],
        ])->assertCreated();

        $this->assertSame(2, RestaurantOrder::where('idempotency_key', 'shared-tenant-key')->count());
    }

    public function test_cancelled_history_does_not_reuse_order_numbers(): void
    {
        $first = $this->postOrder(['idempotency_key' => 'number-history-001'])->assertCreated();
        $firstOrder = RestaurantOrder::findOrFail($first->json('data.id'));
        $this->assertSame('OP-0001', $firstOrder->order_number);
        $firstOrder->update(['status' => 'cancelled']);

        $second = $this->postOrder(['idempotency_key' => 'number-history-002'], ['X-Table-Session-Token' => $first->json('data.tableSession.token')])->assertCreated();
        $secondOrder = RestaurantOrder::findOrFail($second->json('data.id'));

        $this->assertSame('OP-0002', $secondOrder->order_number);
    }

    public function test_deleted_history_does_not_reuse_order_numbers(): void
    {
        $first = $this->postOrder(['idempotency_key' => 'deleted-history-001'])->assertCreated();
        RestaurantOrder::findOrFail($first->json('data.id'))->delete();

        $second = $this->postOrder(['idempotency_key' => 'deleted-history-002'], ['X-Table-Session-Token' => $first->json('data.tableSession.token')])->assertCreated();
        $secondOrder = RestaurantOrder::findOrFail($second->json('data.id'));

        $this->assertSame('OP-0002', $secondOrder->order_number);
    }

    public function test_each_business_has_an_independent_order_sequence(): void
    {
        $this->postOrder(['idempotency_key' => 'business-a-001'])->assertCreated();

        $otherBusiness = Business::create([
            'name' => 'Independent Sequence Restaurant',
            'slug' => 'independent-sequence-restaurant',
            'type' => 'restaurant',
            'is_active' => true,
            'plan' => 'Business',
            'metadata' => ['table_ordering' => ['enabled' => true, 'tables' => ['1']]],
        ]);
        $category = MenuCategory::create(['business_id' => $otherBusiness->id, 'name' => 'Menu']);
        $item = MenuItem::create([
            'business_id' => $otherBusiness->id,
            'category_id' => $category->id,
            'name' => 'Independent Burger',
            'price' => 600,
            'is_available' => true,
        ]);

        $response = $this->postJson('/api/v1/storefront/independent-sequence-restaurant/orders', [
            'table_number' => '1',
            'table_token' => TableToken::generate($otherBusiness->id, '1'),
            'customer_name' => 'Independent Customer',
            'customer_phone' => '03001234567',
            'idempotency_key' => 'business-b-001',
            'items' => [['menu_item_id' => $item->id, 'quantity' => 1]],
        ])->assertCreated();

        $this->assertSame('OP-0001', RestaurantOrder::findOrFail($response->json('data.id'))->order_number);
    }

    public function test_sequential_orders_keep_unique_monotonic_numbers(): void
    {
        $sessionToken = null;
        for ($index = 1; $index <= 5; $index++) {
            $response = $this->postOrder(['idempotency_key' => "number-sequence-{$index}"], $sessionToken ? ['X-Table-Session-Token' => $sessionToken] : [])->assertCreated();
            $sessionToken ??= $response->json('data.tableSession.token');
        }

        $numbers = RestaurantOrder::orderBy('created_at')->pluck('order_number')->all();
        $this->assertSame(['OP-0001', 'OP-0002', 'OP-0003', 'OP-0004', 'OP-0005'], $numbers);
        $this->assertCount(5, array_unique($numbers));
    }

    public function test_invalid_item_rolls_back_customer_order_and_items(): void
    {
        $before = $this->counts();
        $this->postOrder([
            'idempotency_key' => 'rollback-001',
            'items' => [[
                'menu_item_id' => (string) Str::uuid(),
                'quantity' => 1,
            ]],
        ])->assertStatus(409)->assertJsonPath('error.code', 'CART_CHANGED');
        $this->assertSame($before, $this->counts());
        $this->assertDatabaseMissing('restaurant_order_sequences', ['business_id' => $this->business->id]);
    }

    public function test_high_priority_limits_accept_exact_values_and_reject_overflow_without_writes(): void
    {
        $tables = array_map('strval', range(1, 100));
        $this->actingAsMember($this->owner)
            ->putJson('/api/v1/table-ordering/settings', $this->settingsPayload(['tables' => $tables]))
            ->assertOk();

        $this->actingAsMember($this->owner)
            ->putJson('/api/v1/table-ordering/settings', $this->settingsPayload(['tables' => array_merge($tables, ['101'])]))
            ->assertStatus(422);

        $before = $this->counts();
        $this->postOrder(['items' => array_fill(0, 51, [
            'menu_item_id' => $this->item->id,
            'quantity' => 1,
        ])])->assertStatus(422);
        $this->postOrder(['items' => [[
            'menu_item_id' => $this->item->id,
            'quantity' => 51,
        ]]])->assertStatus(422);
        $this->assertSame($before, $this->counts());
    }

    public function test_quantity_types_add_on_payload_and_declared_request_size_fail_cleanly(): void
    {
        foreach ([0, -1, 51, 1.5, '1'] as $quantity) {
            $this->postOrder(['items' => [[
                'menu_item_id' => $this->item->id,
                'quantity' => $quantity,
            ]]])->assertStatus(422);
        }

        $before = $this->counts();
        $this->postOrder(['items' => [[
            'menu_item_id' => $this->item->id,
            'quantity' => 1,
            'add_on_ids' => array_map(fn () => (string) Str::uuid(), range(1, 21)),
        ]]])->assertStatus(422);
        $this->postOrder(['notes' => str_repeat('x', 65537)])->assertStatus(413);
        $this->assertSame($before, $this->counts());
    }

    private function createMember(string $role): User
    {
        $user = User::factory()->create();

        BusinessMember::create([
            'business_id' => $this->business->id,
            'user_id' => $user->id,
            'role' => $role,
            'is_active' => true,
        ]);

        return $user;
    }

    private function actingAsMember(User $user, ?Business $business = null)
    {
        return $this->actingAs($user)->withHeader('X-Business-Id', (string) ($business?->id ?? $this->business->id));
    }

    public function test_switching_table_ordering_off_and_on_keeps_every_table_and_its_printed_qr(): void
    {
        $settings = fn () => $this->actingAsMember($this->owner)->getJson('/api/v1/table-ordering/settings')->assertOk();
        $printed = collect($settings()->json('data.tables'))->pluck('tableToken', 'number')->all();
        $this->assertEquals(['1', '2'], array_keys($printed));
        $this->assertNotEmpty($printed[1]);

        // Off: the page still lists the saved tables (no credentials while off).
        $this->updateTableSettings(['enabled' => false, 'tables' => ['1', '2'], 'confirm_table_removal' => false]);
        $off = $settings();
        $this->assertSame(['1', '2'], array_column($off->json('data.tables'), 'number'));
        $off->assertJsonMissingPath('data.tables.0.tableToken');

        // On again, saving exactly what the page shows: same tables, same tokens; the printed QR still validates.
        $this->actingAsMember($this->owner)
            ->putJson('/api/v1/table-ordering/settings', [
                'enabled' => true,
                'tables' => array_column($off->json('data.tables'), 'number'),
            ])
            ->assertOk();
        $after = collect($settings()->json('data.tables'))->pluck('tableToken', 'number')->all();
        $this->assertSame($printed, $after);
        $this->getJson("/api/v1/storefront/table-test-restaurant/table/validate?table=1&table_token={$printed[1]}")
            ->assertOk()
            ->assertJsonPath('data.valid', true);
    }

    public function test_a_save_that_drops_tables_is_refused_unless_the_removal_is_confirmed(): void
    {
        $token = $this->settingsToken('1', $this->owner);
        $before = $this->business->fresh()->metadata['table_ordering'];

        // A toggle sent with an empty list (a stale page) neither deletes the tables nor revokes their QR codes.
        $this->actingAsMember($this->owner)
            ->putJson('/api/v1/table-ordering/settings', ['enabled' => false, 'tables' => []])
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'TABLE_REMOVAL_NOT_CONFIRMED')
            ->assertJsonPath('error.details.removed_count', 2)
            ->assertJsonPath('error.details.removed_tables', ['1', '2']);
        $this->assertSame($before, $this->business->fresh()->metadata['table_ordering']);
        $this->getJson("/api/v1/storefront/table-test-restaurant/table/validate?table=1&table_token={$token}")->assertOk();

        // Confirmed: the removal happens and the removed table's printed QR stops working.
        $this->actingAsMember($this->owner)
            ->putJson('/api/v1/table-ordering/settings', ['enabled' => true, 'tables' => ['2'], 'confirm_table_removal' => true])
            ->assertOk();
        $this->getJson("/api/v1/storefront/table-test-restaurant/table/validate?table=1&table_token={$token}")->assertStatus(422);
    }

    private function settingsPayload(array $overrides = []): array
    {
        return array_merge([
            'enabled' => true,
            'tables' => ['1', '2'],
            'require_customer_name' => true,
            'require_customer_phone' => true,
            'auto_confirm' => true,
            // These tests change the table list on purpose; the unconfirmed-removal guard has its own tests.
            'confirm_table_removal' => true,
        ], $overrides);
    }

    private function updateTableSettings(array $overrides): void
    {
        $this->actingAsMember($this->owner)
            ->putJson('/api/v1/table-ordering/settings', $this->settingsPayload($overrides))
            ->assertOk();

        $this->business->refresh();
    }

    private function postOrder(array $overrides = [], array $headers = [])
    {
        $payload = array_merge([
            'table_number' => '1',
            'table_token' => TableToken::generate($this->business->id, '1'),
            'items' => [[
                'menu_item_id' => $this->item->id,
                'quantity' => 1,
            ]],
            'customer_name' => 'Table Customer',
            'customer_phone' => '+923001234567',
        ], $overrides);

        return $this->withHeaders($headers)->postJson('/api/v1/storefront/table-test-restaurant/orders', $payload);
    }

    private function settingsToken(string $tableNumber, User $user, ?Business $business = null): string
    {
        $response = $this->actingAsMember($user, $business)
            ->getJson('/api/v1/table-ordering/settings')
            ->assertOk();

        foreach ($response->json('data.tables') as $table) {
            if ((string) $table['number'] === $tableNumber) {
                return $table['tableToken'];
            }
        }

        $this->fail("Table {$tableNumber} was not returned by settings.");
    }

    private function counts(): array
    {
        return [
            'customers' => Customer::count(),
            'orders' => RestaurantOrder::count(),
            'items' => RestaurantOrderItem::count(),
        ];
    }

    public function test_staging_dashboard_generates_staging_qr_url(): void
    {
        config(['storefront.base_domain' => 'staging.orderpilot.pk']);

        $response = $this->actingAsMember($this->owner)
            ->getJson('/api/v1/table-ordering/settings')
            ->assertOk();

        $table1 = $response->json('data.tables.0');
        $url = $table1['url'];
        $token = $table1['tableToken'];

        $parsedUrl = parse_url($url);

        $this->assertEquals('table-test-restaurant.staging.orderpilot.pk', $parsedUrl['host']);
        $this->assertNotEquals('table-test-restaurant.orderpilot.pk', $parsedUrl['host']);
        $this->assertStringContainsString('table_token='.$token, $url);
    }

    public function test_generated_staging_qr_token_validates_on_staging_host(): void
    {
        config(['storefront.base_domain' => 'staging.orderpilot.pk']);

        $token = $this->settingsToken('1', $this->owner);

        $this->getJson("/api/v1/storefront/table-test-restaurant/table/validate?table=1&table_token={$token}", [
            'X-Storefront-Host' => 'table-test-restaurant.staging.orderpilot.pk',
        ])
            ->assertOk()
            ->assertJsonPath('data.valid', true)
            ->assertJsonPath('data.table', '1');
    }

    public function test_production_table_qr_url_and_validation_remains_unchanged(): void
    {
        config(['storefront.base_domain' => 'orderpilot.pk']);

        $response = $this->actingAsMember($this->owner)
            ->getJson('/api/v1/table-ordering/settings')
            ->assertOk();

        $table1 = $response->json('data.tables.0');
        $parsedUrl = parse_url($table1['url']);

        $this->assertEquals('table-test-restaurant.orderpilot.pk', $parsedUrl['host']);

        $token = $this->settingsToken('1', $this->owner);

        $this->getJson("/api/v1/storefront/table-test-restaurant/table/validate?table=1&table_token={$token}", [
            'X-Storefront-Host' => 'table-test-restaurant.orderpilot.pk',
        ])
            ->assertOk()
            ->assertJsonPath('data.valid', true)
            ->assertJsonPath('data.table', '1');
    }

    public function test_mixed_case_db_slug_staging_and_production_table_qr_end_to_end(): void
    {
        $mixedCaseBusiness = Business::create([
            'name' => 'Test Restaurant M5EmV',
            'slug' => 'test-restaurant-m5EmV',
            'type' => 'restaurant',
            'is_active' => true,
            'plan' => 'Business',
            'metadata' => [
                'table_ordering' => [
                    'enabled' => true,
                    'tables' => ['1'],
                    'require_customer_name' => true,
                    'require_customer_phone' => true,
                    'auto_confirm' => true,
                ],
            ],
        ]);

        $mixedOwner = User::factory()->create();
        BusinessMember::create([
            'business_id' => $mixedCaseBusiness->id,
            'user_id' => $mixedOwner->id,
            'role' => 'owner',
            'is_active' => true,
        ]);

        // Staging assertion
        config(['storefront.base_domain' => 'staging.orderpilot.pk']);

        $token = $this->settingsToken('1', $mixedOwner, $mixedCaseBusiness);

        // 1. Loads /menu
        $this->getJson('/api/v1/storefront/test-restaurant-m5emv/menu', [
            'X-Storefront-Host' => 'test-restaurant-m5emv.staging.orderpilot.pk',
        ])
            ->assertOk()
            ->assertJsonPath('data.restaurant.slug', 'test-restaurant-m5EmV');

        // 2. Validates generated Table QR token
        $this->getJson("/api/v1/storefront/test-restaurant-m5emv/table/validate?table=1&table_token={$token}", [
            'X-Storefront-Host' => 'test-restaurant-m5emv.staging.orderpilot.pk',
        ])
            ->assertOk()
            ->assertJsonPath('data.valid', true)
            ->assertJsonPath('data.table', '1');

        // 3. Generates staging QR URL using lowercase hostname
        $settingsRes = $this->actingAsMember($mixedOwner, $mixedCaseBusiness)
            ->getJson('/api/v1/table-ordering/settings')
            ->assertOk();
        $tableUrl = $settingsRes->json('data.tables.0.url');
        $parsedUrl = parse_url($tableUrl);
        $this->assertEquals('test-restaurant-m5emv.staging.orderpilot.pk', $parsedUrl['host']);

        // Production assertion
        config(['storefront.base_domain' => 'orderpilot.pk']);

        $this->getJson('/api/v1/storefront/test-restaurant-m5emv/menu', [
            'X-Storefront-Host' => 'test-restaurant-m5emv.orderpilot.pk',
        ])
            ->assertOk()
            ->assertJsonPath('data.restaurant.slug', 'test-restaurant-m5EmV');

        $this->getJson("/api/v1/storefront/test-restaurant-m5emv/table/validate?table=1&table_token={$token}", [
            'X-Storefront-Host' => 'test-restaurant-m5emv.orderpilot.pk',
        ])
            ->assertOk()
            ->assertJsonPath('data.valid', true)
            ->assertJsonPath('data.table', '1');
    }
}
