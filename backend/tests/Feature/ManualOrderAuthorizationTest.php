<?php

namespace Tests\Feature;

use App\Domain\Restaurant\Services\OrderAuthorizationContext;
use App\Domain\Restaurant\Services\RestaurantOrderService;
use App\Models\Business;
use App\Models\BusinessMember;
use App\Models\Customer;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ManualOrderAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    private RestaurantOrderService $orderService;
    private Business $business;
    private MenuCategory $category;
    private MenuItem $item;
    private Customer $customer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->orderService = app(RestaurantOrderService::class);

        // Create restaurant closed by default and does not accept orders when closed
        $this->business = Business::create([
            'name' => 'Pizza Authority',
            'slug' => 'pizza-authority',
            'type' => 'restaurant',
            'phone' => '+923001112244',
            'metadata' => [
                'delivery_fee' => 150.0,
                'accept_orders_when_closed' => false,
                'payment_settings' => [
                    'cod_enabled' => true,
                    'default_payment_method' => 'cod',
                ],
                'business_hours' => [
                    'monday' => ['open' => '10:00', 'close' => '11:00', 'closed' => true],
                    'tuesday' => ['open' => '10:00', 'close' => '11:00', 'closed' => true],
                    'wednesday' => ['open' => '10:00', 'close' => '11:00', 'closed' => true],
                    'thursday' => ['open' => '10:00', 'close' => '11:00', 'closed' => true],
                    'friday' => ['open' => '10:00', 'close' => '11:00', 'closed' => true],
                    'saturday' => ['open' => '10:00', 'close' => '11:00', 'closed' => true],
                    'sunday' => ['open' => '10:00', 'close' => '11:00', 'closed' => true],
                ],
            ],
        ]);

        $this->category = MenuCategory::create([
            'business_id' => $this->business->id,
            'name' => 'Pizzas',
        ]);

        $this->item = MenuItem::create([
            'business_id' => $this->business->id,
            'category_id' => $this->category->id,
            'name' => 'Large Fajita',
            'price' => 1200.0,
            'is_available' => true,
        ]);

        $this->customer = Customer::create([
            'business_id' => $this->business->id,
            'name' => 'Hamza',
            'phone' => '+923001234599',
        ]);
    }

    private function getValidOrderPayload(array $overrides = []): array
    {
        return array_merge([
            'customer_id' => $this->customer->id,
            'fulfillment_type' => 'pickup',
            'items' => [
                [
                    'menu_item_id' => $this->item->id,
                    'name' => $this->item->name,
                    'price' => 1200.0,
                    'quantity' => 1,
                ],
            ],
        ], $overrides);
    }

    public function test_owner_can_override_operating_hours(): void
    {
        $owner = User::factory()->create(['email' => 'owner@pizza.com']);
        BusinessMember::create([
            'business_id' => $this->business->id,
            'user_id' => $owner->id,
            'role' => 'owner',
            'is_active' => true,
        ]);

        $authContext = OrderAuthorizationContext::forUser($owner, $this->business);
        $order = $this->orderService->createManualOrder(
            $this->business->id,
            $this->getValidOrderPayload(['override_operating_hours' => true]),
            $authContext
        );

        $this->assertNotNull($order->id);
        $this->assertStringContainsString('Operating hours overridden by [owner] owner@pizza.com', $order->notes);
    }

    public function test_manager_can_apply_manual_discount(): void
    {
        $manager = User::factory()->create(['email' => 'manager@pizza.com']);
        BusinessMember::create([
            'business_id' => $this->business->id,
            'user_id' => $manager->id,
            'role' => 'manager',
            'is_active' => true,
        ]);

        $authContext = OrderAuthorizationContext::forUser($manager, $this->business);
        $order = $this->orderService->createManualOrder(
            $this->business->id,
            $this->getValidOrderPayload([
                'override_operating_hours' => true,
                'authorized_discount' => [
                    'amount' => 200.0,
                    'reason' => 'VIP loyalty discount',
                ],
            ]),
            $authContext
        );

        $this->assertEquals(200.0, (float) $order->discount);
        $this->assertEquals(1000.0, (float) $order->total);
        $this->assertStringContainsString('Authorized discount of PKR 200 applied by [manager] manager@pizza.com', $order->notes);
        $this->assertStringContainsString('Reason: VIP loyalty discount', $order->notes);
    }

    public function test_operator_denied_override_hours_when_not_permitted(): void
    {
        $operator = User::factory()->create(['email' => 'staff@pizza.com']);
        BusinessMember::create([
            'business_id' => $this->business->id,
            'user_id' => $operator->id,
            'role' => 'operator',
            'is_active' => true,
        ]);

        $authContext = OrderAuthorizationContext::forUser($operator, $this->business);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('UNAUTHORIZED_OVERRIDE');

        $this->orderService->createManualOrder(
            $this->business->id,
            $this->getValidOrderPayload(['override_operating_hours' => true]),
            $authContext
        );
    }

    public function test_operator_denied_discount_when_not_permitted(): void
    {
        $operator = User::factory()->create(['email' => 'staff2@pizza.com']);
        BusinessMember::create([
            'business_id' => $this->business->id,
            'user_id' => $operator->id,
            'role' => 'operator',
            'is_active' => true,
        ]);

        // Temporarily allow accept when closed so hours check passes
        $this->business->update(['metadata' => array_merge($this->business->metadata, ['accept_orders_when_closed' => true])]);

        $authContext = OrderAuthorizationContext::forUser($operator, $this->business);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('UNAUTHORIZED_DISCOUNT');

        $this->orderService->createManualOrder(
            $this->business->id,
            $this->getValidOrderPayload([
                'authorized_discount' => [
                    'amount' => 150.0,
                    'reason' => 'Staff discount attempt',
                ],
            ]),
            $authContext
        );
    }

    public function test_operator_allowed_when_explicitly_configured_in_metadata(): void
    {
        $this->business->update([
            'metadata' => array_merge($this->business->metadata, [
                'operator_permissions' => [
                    'override_operating_hours' => true,
                    'apply_manual_discount' => true,
                ],
            ]),
        ]);

        $operator = User::factory()->create(['email' => 'permitted_staff@pizza.com']);
        BusinessMember::create([
            'business_id' => $this->business->id,
            'user_id' => $operator->id,
            'role' => 'operator',
            'is_active' => true,
        ]);

        $authContext = OrderAuthorizationContext::forUser($operator, $this->business);
        $order = $this->orderService->createManualOrder(
            $this->business->id,
            $this->getValidOrderPayload([
                'override_operating_hours' => true,
                'authorized_discount' => [
                    'amount' => 100.0,
                    'reason' => 'Authorized staff allowance',
                ],
            ]),
            $authContext
        );

        $this->assertNotNull($order->id);
        $this->assertEquals(100.0, (float) $order->discount);
    }

    public function test_ai_tools_context_strictly_denied_overrides_and_discounts(): void
    {
        $aiContext = OrderAuthorizationContext::forAi();

        $this->assertFalse($aiContext->canOverrideOperatingHours);
        $this->assertFalse($aiContext->canApplyManualDiscount);
        $this->assertTrue($aiContext->isAi);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('UNAUTHORIZED_OVERRIDE');

        $this->orderService->createManualOrder(
            $this->business->id,
            $this->getValidOrderPayload(['override_operating_hours' => true]),
            $aiContext
        );
    }

    public function test_arbitrary_unauthenticated_or_non_member_denied(): void
    {
        $outsider = User::factory()->create(['email' => 'outsider@gmail.com']);
        // No membership created in $this->business

        $authContext = OrderAuthorizationContext::forUser($outsider, $this->business);
        $this->assertFalse($authContext->canOverrideOperatingHours);
        $this->assertFalse($authContext->canApplyManualDiscount);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('UNAUTHORIZED_OVERRIDE');

        $this->orderService->createManualOrder(
            $this->business->id,
            $this->getValidOrderPayload(['override_operating_hours' => true]),
            $authContext
        );
    }

    public function test_client_declared_operator_id_is_not_trusted_without_auth(): void
    {
        // Client sends fake operator_id='owner-123' in data
        $unauthenticatedContext = OrderAuthorizationContext::forUser(null, $this->business);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('UNAUTHORIZED_OVERRIDE');

        $this->orderService->createManualOrder(
            $this->business->id,
            $this->getValidOrderPayload([
                'operator_id' => 'fake_owner_id_123',
                'authorized_actor' => 'owner@pizza.com',
                'override_operating_hours' => true,
            ]),
            $unauthenticatedContext
        );
    }

    public function test_payload_containing_real_owner_uuid_with_null_auth_context_is_denied(): void
    {
        $realOwner = User::factory()->create(['email' => 'realowner@pizza.com']);
        BusinessMember::create([
            'business_id' => $this->business->id,
            'user_id' => $realOwner->id,
            'role' => 'owner',
            'is_active' => true,
        ]);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('UNAUTHORIZED_OVERRIDE');

        // Call createManualOrder with real owner UUID in operator_id and authContext = null
        $this->orderService->createManualOrder(
            $this->business->id,
            $this->getValidOrderPayload([
                'operator_id' => (string) $realOwner->id,
                'override_operating_hours' => true,
            ]),
            null
        );
    }
}
