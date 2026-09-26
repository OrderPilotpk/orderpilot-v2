<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\BusinessMember;
use App\Models\Customer;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\RestaurantOrder;
use App\Models\RestaurantOrderItem;
use App\Models\User;
use App\Support\TableToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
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
            'metadata' => [
                'table_ordering' => [
                    'enabled' => true,
                    'tables' => ['1', '2'],
                    'require_customer_name' => false,
                    'require_customer_phone' => false,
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

        foreach ([[], ['customer_name' => '   ']] as $customerData) {
            $this->postOrder($customerData)
                ->assertStatus(422)
                ->assertJsonPath('error.code', 'CUSTOMER_NAME_REQUIRED');
        }

        $this->assertSame($before, $this->counts());
    }

    public function test_optional_customer_name_allows_order_without_name(): void
    {
        $response = $this->postOrder();

        $response->assertCreated();
        $this->assertSame(1, RestaurantOrder::count());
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

    public function test_optional_customer_phone_allows_order_without_phone(): void
    {
        $this->postOrder()->assertCreated();
        $this->assertSame(1, Customer::count());
    }

    public function test_both_required_fields_must_be_present_and_valid_order_succeeds(): void
    {
        $this->updateTableSettings([
            'require_customer_name' => true,
            'require_customer_phone' => true,
        ]);

        $this->postOrder()->assertStatus(422)->assertJsonPath('error.code', 'CUSTOMER_NAME_REQUIRED');
        $this->postOrder(['customer_name' => 'A Customer'])->assertStatus(422)->assertJsonPath('error.code', 'CUSTOMER_PHONE_REQUIRED');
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

        $this->postOrder(['table_number' => '99', 'token' => TableToken::generate($this->business->id, '99')])
            ->assertStatus(400)
            ->assertJsonPath('error.code', 'INVALID_TABLE');

        $this->postOrder(['token' => 'not-a-valid-token'])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'VALIDATION_ERROR');

        $this->postOrder(['table_number' => '2', 'token' => TableToken::generate($this->business->id, '1')])
            ->assertStatus(403)
            ->assertJsonPath('error.code', 'INVALID_TOKEN');

        $otherBusiness = Business::create([
            'name' => 'Token Owner Restaurant',
            'slug' => 'token-owner-restaurant',
            'type' => 'restaurant',
            'is_active' => true,
        ]);

        $this->postOrder(['token' => TableToken::generate($otherBusiness->id, '1')])
            ->assertStatus(403)
            ->assertJsonPath('error.code', 'INVALID_TOKEN');

        $this->assertSame($before, $this->counts());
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

    public function test_manager_can_rotate_one_table_and_old_token_is_rejected(): void
    {
        $oldToken = $this->settingsToken('1', $this->manager);

        $rotation = $this->actingAsMember($this->manager)
            ->postJson('/api/v1/table-ordering/tables/1/rotate-token')
            ->assertOk();
        $newToken = $rotation->json('data.token');

        $this->assertNotSame($oldToken, $newToken);
        $this->assertSame($newToken, $this->settingsToken('1', $this->manager));

        $before = $this->counts();
        $this->postOrder(['token' => $oldToken])
            ->assertStatus(403)
            ->assertJsonPath('error.code', 'INVALID_TOKEN');
        $this->assertSame($before, $this->counts());

        $this->postOrder(['token' => $newToken])->assertCreated();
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
            'token' => $tableTwoToken,
            'idempotency_key' => 'table-two-after-rotation',
        ])->assertCreated();
    }

    public function test_removed_or_disabled_table_rejects_old_token_without_side_effects(): void
    {
        $oldToken = $this->settingsToken('1', $this->owner);
        $this->updateTableSettings(['tables' => ['2']]);
        $before = $this->counts();

        $this->postOrder(['token' => $oldToken])
            ->assertStatus(400)
            ->assertJsonPath('error.code', 'INVALID_TABLE');
        $this->assertSame($before, $this->counts());

        $this->updateTableSettings(['tables' => ['1', '2'], 'enabled' => false]);
        $this->postOrder(['token' => $oldToken])
            ->assertStatus(403)
            ->assertJsonPath('error.code', 'TABLE_ORDERING_DISABLED');
        $this->assertSame($before, $this->counts());
    }

    public function test_rotating_token_preserves_existing_order_history(): void
    {
        $token = $this->settingsToken('1', $this->owner);
        $created = $this->postOrder([
            'token' => $token,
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

        $this->postOrder(['token' => $legacyToken])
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
        $this->getJson("/api/v1/storefront/orders/{$orderId}/status?token=wrong")
            ->assertNotFound();

        $this->getJson("/api/v1/storefront/orders/{$orderId}/status", [
            'X-Order-Tracking-Token' => $trackingToken,
        ])->assertOk()
            ->assertJsonPath('data.orderNumber', $created->json('data.orderNumber'))
            ->assertJsonMissingPath('data.id')
            ->assertJsonMissingPath('data.paymentMethod');
    }

    public function test_tracking_token_is_random_and_bound_to_one_order(): void
    {
        $first = $this->postOrder()->assertCreated();
        $second = $this->postOrder([
            'table_number' => '2',
            'token' => TableToken::generate($this->business->id, '2'),
        ])->assertCreated();
        $firstToken = $first->json('data.trackingToken');

        $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $firstToken);
        $this->assertNotSame($first->json('data.id'), $firstToken);

        $this->getJson('/api/v1/storefront/orders/' . $second->json('data.id') . '/status', [
            'X-Order-Tracking-Token' => $firstToken,
        ])->assertNotFound();
    }

    public function test_idempotent_retry_keeps_the_original_tracking_capability(): void
    {
        $first = $this->postOrder(['idempotency_key' => 'tracking-retry'])->assertCreated();
        $second = $this->postOrder(['idempotency_key' => 'tracking-retry'])->assertOk();

        $this->assertSame($first->json('data.id'), $second->json('data.id'));
        $this->assertSame($first->json('data.trackingToken'), $second->json('data.trackingToken'));

        $this->getJson('/api/v1/storefront/orders/' . $first->json('data.id') . '/status', [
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

        $this->getJson('/api/v1/storefront/orders/' . $order->id . '/status', [
            'X-Order-Tracking-Token' => $created->json('data.trackingToken'),
        ])->assertOk()->assertJsonPath('data.status', 'completed');
    }

    public function test_legacy_order_without_tracking_hash_is_not_publicly_exposed(): void
    {
        $created = $this->postOrder()->assertCreated();
        $order = RestaurantOrder::findOrFail($created->json('data.id'));
        $order->update(['tracking_token_hash' => null]);

        $this->getJson('/api/v1/storefront/orders/' . $order->id . '/status', [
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
            'token' => TableToken::generate($otherBusiness->id, '1'),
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

        $second = $this->postOrder(['idempotency_key' => 'number-history-002'])->assertCreated();
        $secondOrder = RestaurantOrder::findOrFail($second->json('data.id'));

        $this->assertSame('OP-0002', $secondOrder->order_number);
    }

    public function test_deleted_history_does_not_reuse_order_numbers(): void
    {
        $first = $this->postOrder(['idempotency_key' => 'deleted-history-001'])->assertCreated();
        RestaurantOrder::findOrFail($first->json('data.id'))->delete();

        $second = $this->postOrder(['idempotency_key' => 'deleted-history-002'])->assertCreated();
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
            'token' => TableToken::generate($otherBusiness->id, '1'),
            'idempotency_key' => 'business-b-001',
            'items' => [['menu_item_id' => $item->id, 'quantity' => 1]],
        ])->assertCreated();

        $this->assertSame('OP-0001', RestaurantOrder::findOrFail($response->json('data.id'))->order_number);
    }

    public function test_sequential_orders_keep_unique_monotonic_numbers(): void
    {
        for ($index = 1; $index <= 5; $index++) {
            $this->postOrder(['idempotency_key' => "number-sequence-{$index}"])->assertCreated();
        }

        $numbers = RestaurantOrder::orderBy('created_at')->pluck('order_number')->all();
        $this->assertSame(['OP-0001', 'OP-0002', 'OP-0003', 'OP-0004', 'OP-0005'], $numbers);
        $this->assertCount(5, array_unique($numbers));
    }

    public function test_invalid_item_rolls_back_customer_order_and_items(): void
    {
        $before = $this->counts();
        $this->withoutExceptionHandling();

        $this->expectException(\InvalidArgumentException::class);
        try {
            $this->postOrder([
                'idempotency_key' => 'rollback-001',
                'items' => [[
                    'menu_item_id' => (string) \Illuminate\Support\Str::uuid(),
                    'quantity' => 1,
                ]],
            ]);
        } finally {
            $this->assertSame($before, $this->counts());
            $this->assertDatabaseMissing('restaurant_order_sequences', ['business_id' => $this->business->id]);
        }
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

    private function settingsPayload(array $overrides = []): array
    {
        return array_merge([
            'enabled' => true,
            'tables' => ['1', '2'],
            'require_customer_name' => false,
            'require_customer_phone' => false,
            'auto_confirm' => true,
        ], $overrides);
    }

    private function updateTableSettings(array $overrides): void
    {
        $this->actingAsMember($this->owner)
            ->putJson('/api/v1/table-ordering/settings', $this->settingsPayload($overrides))
            ->assertOk();

        $this->business->refresh();
    }

    private function postOrder(array $overrides = [])
    {
        $payload = array_merge([
            'table_number' => '1',
            'token' => TableToken::generate($this->business->id, '1'),
            'items' => [[
                'menu_item_id' => $this->item->id,
                'quantity' => 1,
            ]],
        ], $overrides);

        return $this->postJson('/api/v1/storefront/table-test-restaurant/orders', $payload);
    }

    private function settingsToken(string $tableNumber, User $user): string
    {
        $response = $this->actingAsMember($user)
            ->getJson('/api/v1/table-ordering/settings')
            ->assertOk();

        foreach ($response->json('data.tables') as $table) {
            if ((string) $table['number'] === $tableNumber) {
                return $table['token'];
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
}
