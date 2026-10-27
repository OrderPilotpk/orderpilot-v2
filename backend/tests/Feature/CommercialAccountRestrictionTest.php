<?php

namespace Tests\Feature;

use App\Domain\AI\Contracts\ChatbotEngine;
use App\Domain\AI\Services\CustomerChoiceGrounder;
use App\Domain\AI\Tools\CreateOrderTool;
use App\Domain\CommercialBilling\CommercialAccountExposureService;
use App\Domain\CommercialBilling\CommercialAccountLimitService;
use App\Domain\CommercialBilling\CommercialAccountRestrictionService;
use App\Domain\CommercialBilling\CommercialAdjustmentService;
use App\Domain\CommercialBilling\CommercialOrderRestrictedException;
use App\Domain\CommercialBilling\CommercialPaymentService;
use App\Domain\CommercialBilling\CommercialSourceNormalizer;
use App\Domain\CommercialBilling\CommercialStatementService;
use App\Domain\Restaurant\Services\RestaurantCartService;
use App\Domain\Restaurant\Services\RestaurantOrderService;
use App\Jobs\ProcessConversationMessage;
use App\Models\Business;
use App\Models\BusinessBillingStatement;
use App\Models\BusinessMember;
use App\Models\Cart;
use App\Models\CommercialAuditRecord;
use App\Models\Conversation;
use App\Models\Customer;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\Message;
use App\Models\RestaurantOrder;
use App\Models\RestaurantOrderItem;
use App\Models\User;
use App\Services\BusinessPaymentMethodService;
use App\Support\TableToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CommercialAccountRestrictionTest extends TestCase
{
    use RefreshDatabase;

    private int $periodOffset = 1;

    public function test_restriction_lifecycle_rules_validations_and_audit(): void
    {
        $admin = User::factory()->create(['is_superadmin' => true]);
        $owner = User::factory()->create();
        $business = $this->createBusiness();
        BusinessMember::create(['business_id' => $business->id, 'user_id' => $owner->id, 'role' => 'owner', 'is_active' => true]);

        // 1. Cannot restrict without configured account limit
        $this->actingAs($admin)->patchJson("/api/v1/superadmin/commercial-billing/businesses/{$business->id}/restriction", [
            'restricted' => true,
            'reason' => 'First attempt',
        ])->assertStatus(422)->assertJsonFragment(['message' => 'COMMERCIAL_ACCOUNT_LIMIT_NOT_CONFIGURED: Cannot restrict an account without a configured account limit.']);

        // Configure account limit: 6,000,000 PKR
        app(CommercialAccountLimitService::class)->update($business->id, [
            'account_limit_minor' => 6000000,
            'reason' => 'Configure limit',
        ], (string) $admin->id);

        // 2. Cannot restrict while within limit (exposure is 0)
        $this->actingAs($admin)->patchJson("/api/v1/superadmin/commercial-billing/businesses/{$business->id}/restriction", [
            'restricted' => true,
            'reason' => 'Premature restriction attempt',
        ])->assertStatus(422)->assertJsonFragment(['message' => 'COMMERCIAL_ACCOUNT_RESTRICTION_REQUIRES_LIMIT_EXCEEDED: Restriction requires limit_exceeded financial state.']);

        // Create finalized statement to push exposure to 6,500,000 (limit_exceeded)
        $this->createFinalizedStatement($business, 6500000);

        // 3. limit_exceeded ALONE does NOT restrict
        $freshLimit = app(CommercialAccountExposureService::class)->getAccountLimitPayload($business);
        $this->assertSame('limit_exceeded', $freshLimit['state']);
        $this->assertFalse($freshLimit['restriction']['is_restricted']);
        $this->assertSame('unrestricted', $freshLimit['restriction']['state']);
        $this->assertTrue($freshLimit['restriction']['new_billable_orders_allowed']);

        // 4. Reason is required
        $this->actingAs($admin)->patchJson("/api/v1/superadmin/commercial-billing/businesses/{$business->id}/restriction", [
            'restricted' => true,
            'reason' => '',
        ])->assertStatus(422);

        // 5. Tenant cannot mutate restriction
        $this->actingAs($owner)->patchJson("/api/v1/superadmin/commercial-billing/businesses/{$business->id}/restriction", [
            'restricted' => true,
            'reason' => 'Owner attempt',
        ])->assertForbidden();

        // 6. SuperAdmin can manually restrict
        $restrictRes = $this->actingAs($admin)->patchJson("/api/v1/superadmin/commercial-billing/businesses/{$business->id}/restriction", [
            'restricted' => true,
            'reason' => 'Account limit exceeded and payment remains outstanding.',
        ])->assertOk();

        $restrictRes->assertJsonPath('data.restriction.is_restricted', true)
            ->assertJsonPath('data.restriction.state', 'restricted')
            ->assertJsonPath('data.restriction.new_billable_orders_allowed', false)
            ->assertJsonPath('data.restriction.reason', 'Account limit exceeded and payment remains outstanding.')
            ->assertJsonPath('data.restriction.restricted_by_id', (string) $admin->id);

        // Assert business.is_active and commercial_billing_status remain unchanged
        $freshBusiness = $business->fresh();
        $this->assertTrue((bool) $freshBusiness->is_active);
        $this->assertSame('active', $freshBusiness->commercial_billing_status);

        // Assert audit record written once
        $audit = CommercialAuditRecord::withoutGlobalScopes()
            ->where('business_id', $business->id)
            ->where('action', 'account_restricted')
            ->first();
        $this->assertNotNull($audit);
        $this->assertSame('user', $audit->actor_type);
        $this->assertSame((string) $admin->id, $audit->actor_id);
        $this->assertSame('Account limit exceeded and payment remains outstanding.', $audit->reason);
        $this->assertFalse($audit->old_values['is_restricted']);
        $this->assertTrue($audit->new_values['is_restricted']);
        $this->assertSame(6000000, $audit->new_values['account_limit_minor']);
        $this->assertSame(6500000, $audit->new_values['exposure_minor']);

        // 7. Already restricted => NO-OP 422, no second audit
        $this->actingAs($admin)->patchJson("/api/v1/superadmin/commercial-billing/businesses/{$business->id}/restriction", [
            'restricted' => true,
            'reason' => 'Duplicate attempt',
        ])->assertStatus(422)->assertJsonFragment(['message' => 'COMMERCIAL_ACCOUNT_RESTRICTION_NO_CHANGE: The account is already restricted.']);

        $this->assertSame(1, CommercialAuditRecord::withoutGlobalScopes()->where('business_id', $business->id)->where('action', 'account_restricted')->count());

        // 8. Manual unrestrict works
        $unrestrictRes = $this->actingAs($admin)->patchJson("/api/v1/superadmin/commercial-billing/businesses/{$business->id}/restriction", [
            'restricted' => false,
            'reason' => 'Payment agreement reached with management.',
        ])->assertOk();

        $unrestrictRes->assertJsonPath('data.restriction.is_restricted', false)
            ->assertJsonPath('data.restriction.state', 'unrestricted')
            ->assertJsonPath('data.restriction.new_billable_orders_allowed', true)
            ->assertJsonPath('data.restriction.restricted_at', null)
            ->assertJsonPath('data.restriction.reason', null)
            ->assertJsonPath('data.restriction.restricted_by_id', null);

        // Assert unrestrict audit written
        $unrestrictAudit = CommercialAuditRecord::withoutGlobalScopes()
            ->where('business_id', $business->id)
            ->where('action', 'account_unrestricted')
            ->first();
        $this->assertNotNull($unrestrictAudit);
        $this->assertSame((string) $admin->id, $unrestrictAudit->actor_id);
        $this->assertSame('Payment agreement reached with management.', $unrestrictAudit->reason);
        $this->assertTrue($unrestrictAudit->old_values['is_restricted']);
        $this->assertFalse($unrestrictAudit->new_values['is_restricted']);

        // 9. Already unrestricted => NO-OP 422
        $this->actingAs($admin)->patchJson("/api/v1/superadmin/commercial-billing/businesses/{$business->id}/restriction", [
            'restricted' => false,
            'reason' => 'Already unrestricted attempt',
        ])->assertStatus(422)->assertJsonFragment(['message' => 'COMMERCIAL_ACCOUNT_RESTRICTION_NO_CHANGE: The account is not restricted.']);
    }

    public function test_payment_lowering_exposure_does_not_auto_unrestrict(): void
    {
        $admin = User::factory()->create(['is_superadmin' => true]);
        $business = $this->createBusiness();

        // Limit: 6,000,000
        app(CommercialAccountLimitService::class)->update($business->id, [
            'account_limit_minor' => 6000000,
            'reason' => 'Limit setup',
        ], (string) $admin->id);

        // Exposure: 6,500,000
        $statement = $this->createFinalizedStatement($business, 6500000);

        // SuperAdmin restricts
        app(CommercialAccountRestrictionService::class)->update($business->id, [
            'restricted' => true,
            'reason' => 'Over limit restriction',
        ], (string) $admin->id);

        $payload = app(CommercialAccountExposureService::class)->getAccountLimitPayload($business);
        $this->assertTrue($payload['restriction']['is_restricted']);

        // Verified commercial payment of 1,500,000 reduces exposure to 5,000,000
        $payment = app(CommercialPaymentService::class)->submit($business->id, [
            'amount_minor' => 1500000,
            'currency' => 'PKR',
            'payment_method' => 'bank_transfer',
            'external_reference' => 'PAY-REC-1',
        ], 'owner-1');
        app(CommercialPaymentService::class)->verify($payment->id, [
            [
                'statement_id' => $statement->id,
                'amount_minor' => 1500000,
            ],
        ], (string) $admin->id);

        $freshPayload = app(CommercialAccountExposureService::class)->getAccountLimitPayload($business);
        $this->assertSame('within_limit', $freshPayload['state']);
        $this->assertSame(5000000, $freshPayload['exposure']['amount_minor']);

        // CRITICAL ASSERTION: STILL RESTRICTED despite exposure falling below limit!
        $this->assertTrue($freshPayload['restriction']['is_restricted']);
        $this->assertSame('restricted', $freshPayload['restriction']['state']);
        $this->assertFalse($freshPayload['restriction']['new_billable_orders_allowed']);

        // Now SuperAdmin explicitly unrestricts
        $unrestrictedPayload = app(CommercialAccountRestrictionService::class)->update($business->id, [
            'restricted' => false,
            'reason' => 'Exposure now within approved limit after verified payment.',
        ], (string) $admin->id);

        $this->assertFalse($unrestrictedPayload['restriction']['is_restricted']);
        $this->assertSame('unrestricted', $unrestrictedPayload['restriction']['state']);
        $this->assertTrue($unrestrictedPayload['restriction']['new_billable_orders_allowed']);
    }

    public function test_table_qr_blocks_new_order_without_side_effects_when_restricted(): void
    {
        $admin = User::factory()->create(['is_superadmin' => true]);
        $business = $this->createBusiness();
        $this->setupStorefrontTableOrdering($business);

        $category = MenuCategory::create([
            'business_id' => $business->id,
            'name' => 'Burgers',
            'sort_order' => 1,
            'is_active' => true,
        ]);
        $item = MenuItem::create([
            'business_id' => $business->id,
            'category_id' => $category->id,
            'name' => 'Zinger Burger',
            'price' => 500,
            'is_available' => true,
        ]);

        // Restrict business
        app(CommercialAccountLimitService::class)->update($business->id, [
            'account_limit_minor' => 6000000,
            'reason' => 'Limit setup',
        ], (string) $admin->id);
        $this->createFinalizedStatement($business, 6500000);
        app(CommercialAccountRestrictionService::class)->update($business->id, [
            'restricted' => true,
            'reason' => 'Over limit restriction',
        ], (string) $admin->id);

        $ordersBefore = RestaurantOrder::count();
        $itemsBefore = RestaurantOrderItem::count();
        $customersBefore = Customer::count();

        // Customer attempts table QR order
        $response = $this->postJson("/api/v1/storefront/{$business->slug}/orders", [
            'table_number' => '1',
            'table_token' => TableToken::generate($business->id, '1'),
            'customer_name' => 'Guest Dine In',
            'customer_phone' => '+923001234567',
            'payment_method' => 'cod',
            'items' => [
                ['menu_item_id' => $item->id, 'quantity' => 1],
            ],
        ]);

        // Assert safe 403 error
        $response->assertStatus(403)
            ->assertJsonPath('error.code', 'ORDERING_TEMPORARILY_UNAVAILABLE')
            ->assertJsonPath('error.message', 'New online orders are temporarily unavailable for this restaurant. Please contact the restaurant directly.');

        // Assert response does NOT leak debt or commercial details
        $content = (string) $response->getContent();
        $this->assertStringNotContainsString('debt', $content);
        $this->assertStringNotContainsString('limit', $content);
        $this->assertStringNotContainsString('billing', $content);
        $this->assertStringNotContainsString('unpaid', $content);

        // Assert NO side effects: no order, no order items, no guest customer created
        $this->assertSame($ordersBefore, RestaurantOrder::count());
        $this->assertSame($itemsBefore, RestaurantOrderItem::count());
        $this->assertSame($customersBefore, Customer::count());
    }

    public function test_table_qr_idempotent_replay_succeeds_even_when_restricted(): void
    {
        $admin = User::factory()->create(['is_superadmin' => true]);
        $business = $this->createBusiness();
        $this->setupStorefrontTableOrdering($business);

        $category = MenuCategory::create([
            'business_id' => $business->id,
            'name' => 'Burgers',
            'sort_order' => 1,
            'is_active' => true,
        ]);
        $item = MenuItem::create([
            'business_id' => $business->id,
            'category_id' => $category->id,
            'name' => 'Zinger Burger',
            'price' => 500,
            'is_available' => true,
        ]);

        $idempotencyKey = 'table-qr-idemp-'.uniqid();

        // 1. Place order successfully while UNRESTRICTED
        $initialRes = $this->postJson("/api/v1/storefront/{$business->slug}/orders", [
            'table_number' => '1',
            'table_token' => TableToken::generate($business->id, '1'),
            'customer_name' => 'Guest Dine In',
            'customer_phone' => '+923001234567',
            'payment_method' => 'cod',
            'idempotency_key' => $idempotencyKey,
            'items' => [
                ['menu_item_id' => $item->id, 'quantity' => 1],
            ],
        ])->assertCreated();

        $orderId = $initialRes->json('data.id');
        $this->assertNotNull($orderId);

        // 2. Now RESTRICT business
        app(CommercialAccountLimitService::class)->update($business->id, [
            'account_limit_minor' => 6000000,
            'reason' => 'Limit setup',
        ], (string) $admin->id);
        $this->createFinalizedStatement($business, 6500000);
        app(CommercialAccountRestrictionService::class)->update($business->id, [
            'restricted' => true,
            'reason' => 'Over limit restriction',
        ], (string) $admin->id);

        $orderCountBeforeReplay = RestaurantOrder::count();

        // 3. Replay exact same idempotency key
        $replayRes = $this->postJson("/api/v1/storefront/{$business->slug}/orders", [
            'table_number' => '1',
            'table_token' => TableToken::generate($business->id, '1'),
            'customer_name' => 'Guest Dine In',
            'customer_phone' => '+923001234567',
            'payment_method' => 'cod',
            'idempotency_key' => $idempotencyKey,
            'items' => [
                ['menu_item_id' => $item->id, 'quantity' => 1],
            ],
        ])->assertOk();

        // Assert existing order returned, no duplicate created
        $this->assertSame($orderId, $replayRes->json('data.id'));
        $this->assertSame($orderCountBeforeReplay, RestaurantOrder::count());
    }

    public function test_whatsapp_ai_blocks_new_order_and_leaves_cart_active_when_restricted(): void
    {
        $admin = User::factory()->create(['is_superadmin' => true]);
        $business = $this->createBusiness();

        $customer = Customer::create([
            'business_id' => $business->id,
            'name' => 'WhatsApp Customer',
            'phone' => '+923009876543',
            'delivery_address' => 'Test Address 123',
        ]);

        $conversation = Conversation::create([
            'business_id' => $business->id,
            'customer_id' => $customer->id,
            'status' => 'active',
            'channel' => 'whatsapp',
        ]);

        $category = MenuCategory::create([
            'business_id' => $business->id,
            'name' => 'Fast Food',
            'sort_order' => 1,
            'is_active' => true,
        ]);
        $item = MenuItem::create([
            'business_id' => $business->id,
            'category_id' => $category->id,
            'name' => 'Club Sandwich',
            'price' => 600,
            'is_available' => true,
        ]);

        $conversationId = (string) $conversation->id;
        $cartService = app(RestaurantCartService::class);
        $cart = $cartService->getOrCreateCart($business->id, $conversationId);
        $cart->update(['customer_id' => $customer->id]);
        $cartService->addItem($cart, $item->id, 1);

        // Restrict business
        app(CommercialAccountLimitService::class)->update($business->id, [
            'account_limit_minor' => 6000000,
            'reason' => 'Limit setup',
        ], (string) $admin->id);
        $this->createFinalizedStatement($business, 6500000);
        app(CommercialAccountRestrictionService::class)->update($business->id, [
            'restricted' => true,
            'reason' => 'Over limit restriction',
        ], (string) $admin->id);

        $orderCountBefore = RestaurantOrder::count();

        $serverAuthContext = \App\Domain\AI\Services\ServerIssuedAuthorizationContext::issue($business->id, $conversationId, \App\Domain\AI\Services\ServerIssuedAuthorizationContext::OP_SYSTEM_ORDER);

        // Attempt order creation via RestaurantOrderService
        $orderService = app(RestaurantOrderService::class);

        try {
            $orderService->createFromCart($business->id, $conversationId, [
                'fulfillment_type' => 'delivery',
                'delivery_address' => 'Test Address 123',
                'payment_method' => 'cod',
            ], null, $serverAuthContext);
            $this->fail('Expected CommercialOrderRestrictedException to be thrown.');
        } catch (CommercialOrderRestrictedException $exception) {
            $this->assertStringContainsString('ORDERING_TEMPORARILY_UNAVAILABLE', $exception->getMessage());
            $this->assertStringContainsString(CommercialOrderRestrictedException::SAFE_MESSAGE, $exception->getMessage());
        }

        // Assert NO order created
        $this->assertSame($orderCountBefore, RestaurantOrder::count());

        // Assert cart remains active (NOT converted)
        $this->assertSame('active', $cart->fresh()->status);
    }

    public function test_whatsapp_ai_idempotent_replay_succeeds_even_when_restricted(): void
    {
        $admin = User::factory()->create(['is_superadmin' => true]);
        $business = $this->createBusiness();

        $customer = Customer::create([
            'business_id' => $business->id,
            'name' => 'WhatsApp Customer',
            'phone' => '+923009876543',
            'delivery_address' => 'Test Address 123',
        ]);

        $conversation = Conversation::create([
            'business_id' => $business->id,
            'customer_id' => $customer->id,
            'status' => 'active',
            'channel' => 'whatsapp',
        ]);

        $category = MenuCategory::create([
            'business_id' => $business->id,
            'name' => 'Fast Food',
            'sort_order' => 1,
            'is_active' => true,
        ]);
        $item = MenuItem::create([
            'business_id' => $business->id,
            'category_id' => $category->id,
            'name' => 'Club Sandwich',
            'price' => 600,
            'is_available' => true,
        ]);

        $conversationId = (string) $conversation->id;
        $cartService = app(RestaurantCartService::class);
        $cart = $cartService->getOrCreateCart($business->id, $conversationId);
        $cart->update(['customer_id' => $customer->id]);
        $cartService->addItem($cart, $item->id, 1);

        $orderService = app(RestaurantOrderService::class);
        $idempotencyKey = 'wa-idemp-'.uniqid();
        $serverAuthContext = \App\Domain\AI\Services\ServerIssuedAuthorizationContext::issue($business->id, $conversationId, \App\Domain\AI\Services\ServerIssuedAuthorizationContext::OP_SYSTEM_ORDER);

        // 1. Create order while UNRESTRICTED
        $createdOrderData = $orderService->createFromCart(
            $business->id,
            $conversationId,
            [
                'fulfillment_type' => 'delivery',
                'delivery_address' => 'Test Address 123',
                'payment_method' => 'cod',
            ],
            $idempotencyKey,
            $serverAuthContext
        );
        $this->assertNotEmpty($createdOrderData['order_number']);

        // 2. Now RESTRICT business
        app(CommercialAccountLimitService::class)->update($business->id, [
            'account_limit_minor' => 6000000,
            'reason' => 'Limit setup',
        ], (string) $admin->id);
        $this->createFinalizedStatement($business, 6500000);
        app(CommercialAccountRestrictionService::class)->update($business->id, [
            'restricted' => true,
            'reason' => 'Over limit restriction',
        ], (string) $admin->id);

        $orderCountBeforeReplay = RestaurantOrder::count();

        // 3. Replay with exact same idempotency key
        $replayOrderData = $orderService->createFromCart(
            $business->id,
            $conversationId,
            [
                'fulfillment_type' => 'delivery',
                'delivery_address' => 'Test Address 123',
                'payment_method' => 'cod',
            ],
            $idempotencyKey,
            $serverAuthContext
        );

        $this->assertSame($createdOrderData['order_number'], $replayOrderData['order_number']);
        $this->assertSame($orderCountBeforeReplay, RestaurantOrder::count());
    }

    public function test_dashboard_manual_order_remains_allowed_for_restricted_restaurant(): void
    {
        $admin = User::factory()->create(['is_superadmin' => true]);
        $owner = User::factory()->create();
        $business = $this->createBusiness();
        BusinessMember::create(['business_id' => $business->id, 'user_id' => $owner->id, 'role' => 'owner', 'is_active' => true]);

        $category = MenuCategory::create([
            'business_id' => $business->id,
            'name' => 'Dishes',
            'sort_order' => 1,
            'is_active' => true,
        ]);
        $item = MenuItem::create([
            'business_id' => $business->id,
            'category_id' => $category->id,
            'name' => 'Chicken Karahi',
            'price' => 1200,
            'is_available' => true,
        ]);

        // Restrict business
        app(CommercialAccountLimitService::class)->update($business->id, [
            'account_limit_minor' => 6000000,
            'reason' => 'Limit setup',
        ], (string) $admin->id);
        $this->createFinalizedStatement($business, 6500000);
        app(CommercialAccountRestrictionService::class)->update($business->id, [
            'restricted' => true,
            'reason' => 'Over limit restriction',
        ], (string) $admin->id);

        // Dashboard manual order creation
        $orderService = app(RestaurantOrderService::class);
        $manualOrder = $orderService->createManualOrder($business->id, [
            'customer_name' => 'Phone Call Customer',
            'customer_phone' => '+923001112233',
            'fulfillment_type' => 'delivery',
            'delivery_address' => 'House 1, Street 2',
            'payment_method' => 'cod',
            'items' => [
                ['menu_item_id' => $item->id, 'quantity' => 1],
            ],
        ]);

        $this->assertNotNull($manualOrder);
        $this->assertSame('dashboard', $manualOrder->source);

        // Assert CommercialSourceNormalizer treats manual/dashboard as non-billable
        $normalizer = new CommercialSourceNormalizer;
        $normalized = $normalizer->normalize($manualOrder);
        $this->assertSame(CommercialSourceNormalizer::MANUAL, $normalized['source']);
        $this->assertFalse($normalized['billable']);
    }

    public function test_existing_orders_remain_operable_and_fulfillable_through_completion(): void
    {
        $admin = User::factory()->create(['is_superadmin' => true]);
        $owner = User::factory()->create();
        $business = $this->createBusiness();
        BusinessMember::create(['business_id' => $business->id, 'user_id' => $owner->id, 'role' => 'owner', 'is_active' => true]);

        $customer = Customer::create([
            'business_id' => $business->id,
            'name' => 'Existing Customer',
            'phone' => '+923001234567',
        ]);

        // Create an existing billable order BEFORE restriction
        $order = RestaurantOrder::create([
            'business_id' => $business->id,
            'customer_id' => $customer->id,
            'order_number' => 'ORD-1001',
            'status' => 'new',
            'source' => 'whatsapp_ai',
            'fulfillment_type' => 'delivery',
            'subtotal' => 1000,
            'total' => 1000,
            'payment_status' => 'pending',
            'payment_method' => 'cod',
            'placed_at' => now(),
        ]);

        // Restrict business
        app(CommercialAccountLimitService::class)->update($business->id, [
            'account_limit_minor' => 6000000,
            'reason' => 'Limit setup',
        ], (string) $admin->id);
        $this->createFinalizedStatement($business, 6500000);
        app(CommercialAccountRestrictionService::class)->update($business->id, [
            'restricted' => true,
            'reason' => 'Over limit restriction',
        ], (string) $admin->id);

        // Move existing order through status workflow: new -> confirmed -> preparing -> ready -> completed
        $this->actingAs($owner)->patchJson("/api/v1/orders/{$order->id}/status", ['status' => 'confirmed'])->assertOk();
        $this->assertSame('confirmed', $order->fresh()->status);

        $this->actingAs($owner)->patchJson("/api/v1/orders/{$order->id}/status", ['status' => 'preparing'])->assertOk();
        $this->assertSame('preparing', $order->fresh()->status);

        $this->actingAs($owner)->patchJson("/api/v1/orders/{$order->id}/status", ['status' => 'ready'])->assertOk();
        $this->assertSame('ready', $order->fresh()->status);

        $this->actingAs($owner)->patchJson("/api/v1/orders/{$order->id}/status", ['status' => 'completed'])->assertOk();
        $this->assertSame('completed', $order->fresh()->status);
    }

    public function test_read_contracts_superadmin_full_vs_tenant_masked(): void
    {
        $admin = User::factory()->create(['is_superadmin' => true]);
        $owner = User::factory()->create();
        $business = $this->createBusiness();
        BusinessMember::create(['business_id' => $business->id, 'user_id' => $owner->id, 'role' => 'owner', 'is_active' => true]);

        // Restrict business
        app(CommercialAccountLimitService::class)->update($business->id, [
            'account_limit_minor' => 6000000,
            'reason' => 'Limit setup',
        ], (string) $admin->id);
        $this->createFinalizedStatement($business, 6500000);
        app(CommercialAccountRestrictionService::class)->update($business->id, [
            'restricted' => true,
            'reason' => 'Internal superadmin debt restriction note',
        ], (string) $admin->id);

        // 1. SuperAdmin Read Contract: Full Details
        $adminRes = $this->actingAs($admin)->getJson("/api/v1/superadmin/commercial-billing/businesses/{$business->id}/account-limit")->assertOk();
        $adminRes->assertJsonPath('data.state', 'limit_exceeded')
            ->assertJsonPath('data.restriction.state', 'restricted')
            ->assertJsonPath('data.restriction.is_restricted', true)
            ->assertJsonPath('data.restriction.new_billable_orders_allowed', false)
            ->assertJsonPath('data.restriction.reason', 'Internal superadmin debt restriction note')
            ->assertJsonPath('data.restriction.restricted_by_id', (string) $admin->id);
        $this->assertNotNull($adminRes->json('data.restriction.restricted_at'));

        // Also check superadmin business details endpoint
        $adminBizRes = $this->actingAs($admin)->getJson("/api/v1/superadmin/commercial-billing/businesses/{$business->id}")->assertOk();
        $adminBizRes->assertJsonPath('data.restriction.state', 'restricted')
            ->assertJsonPath('data.restriction.is_restricted', true);

        // 2. Tenant Read Contract: Masked Safe Details
        $tenantRes = $this->actingAs($owner)->getJson('/api/v1/billing/overview')->assertOk();
        $tenantRes->assertJsonPath('data.account_protection.state', 'limit_exceeded')
            ->assertJsonPath('data.account_protection.restriction.state', 'restricted')
            ->assertJsonPath('data.account_protection.restriction.is_restricted', true)
            ->assertJsonPath('data.account_protection.restriction.new_billable_orders_allowed', false);
        $this->assertNotNull($tenantRes->json('data.account_protection.restriction.restricted_at'));

        // CRITICAL ASSERTION: Tenant MUST NOT receive internal reason or restricted_by_id
        $tenantProtection = $tenantRes->json('data.account_protection.restriction');
        $this->assertArrayNotHasKey('reason', $tenantProtection);
        $this->assertArrayNotHasKey('restriction_reason', $tenantProtection);
        $this->assertArrayNotHasKey('restricted_by_id', $tenantProtection);
    }

    public function test_create_order_tool_returns_safe_structured_result_when_restricted(): void
    {
        $admin = User::factory()->create(['is_superadmin' => true]);
        $business = $this->createBusiness();

        $customer = Customer::create([
            'business_id' => $business->id,
            'name' => 'Tool Customer',
            'phone' => '+923009876543',
            'delivery_address' => 'House 42, St 5, PECHS',
        ]);

        $conversation = Conversation::create([
            'business_id' => $business->id,
            'customer_id' => $customer->id,
            'status' => 'active',
            'channel' => 'whatsapp',
        ]);

        $category = MenuCategory::create([
            'business_id' => $business->id,
            'name' => 'Fast Food',
        ]);
        $item = MenuItem::create([
            'business_id' => $business->id,
            'category_id' => $category->id,
            'name' => 'Club Sandwich',
            'price' => 600,
            'is_available' => true,
        ]);

        $cartService = app(RestaurantCartService::class);
        $cart = $cartService->getOrCreateCart($business->id, (string) $conversation->id);
        $cart->update(['customer_id' => $customer->id]);
        $cartService->addItem($cart, $item->id, 1);

        // Restrict business
        app(CommercialAccountLimitService::class)->update($business->id, [
            'account_limit_minor' => 6000000,
            'reason' => 'Limit setup',
        ], (string) $admin->id);
        $this->createFinalizedStatement($business, 6500000);
        app(CommercialAccountRestrictionService::class)->update($business->id, [
            'restricted' => true,
            'reason' => 'Over limit restriction',
        ], (string) $admin->id);

        $tool = app(CreateOrderTool::class);
        $result = $tool->execute([
            'fulfillment_type' => 'delivery',
            'payment_method' => 'cod',
            'delivery_address' => 'House 42, St 5, PECHS',
        ], [
            'business_id' => (string) $business->id,
            'conversation_id' => (string) $conversation->id,
            'incoming_text' => 'House 42, St 5, PECHS cod pe bhej do',
        ]);

        $this->assertArrayHasKey('error', $result);
        $this->assertSame('ORDERING_TEMPORARILY_UNAVAILABLE', $result['error']);
        $this->assertSame('New online orders are temporarily unavailable for this restaurant. Please contact the restaurant directly.', $result['message']);

        // Assert response does NOT leak debt or commercial details
        $encoded = json_encode($result);
        $this->assertStringNotContainsString('debt', $encoded);
        $this->assertStringNotContainsString('limit', $encoded);
        $this->assertStringNotContainsString('billing', $encoded);

        // Assert no order was created in DB and cart remains active
        $this->assertSame(0, RestaurantOrder::count());
        $this->assertSame('active', $cart->fresh()->status);
    }

    public function test_process_conversation_message_deterministic_checkout_sends_safe_unavailable_reply_when_restricted(): void
    {
        $admin = User::factory()->create(['is_superadmin' => true]);
        $business = $this->createBusiness();
        $business->update([
            'metadata' => array_merge($business->metadata ?? [], [
                'delivery_enabled' => true,
                'pickup_enabled' => false,
            ]),
        ]);

        $customer = Customer::create([
            'business_id' => $business->id,
            'name' => 'Deterministic Customer',
            'phone' => '+923009876543',
            'delivery_address' => 'House 12, Latifabad Unit 7',
        ]);

        $conversation = Conversation::create([
            'business_id' => $business->id,
            'customer_id' => $customer->id,
            'channel' => 'test',
            'handling_mode' => 'ai',
            'metadata' => [
                'delivery_address' => $customer->delivery_address,
                'delivery_address_state' => [
                    'address' => $customer->delivery_address,
                    'source' => 'current_customer_text',
                    'source_message_id' => 'msg-1',
                ],
            ],
        ]);

        $category = MenuCategory::create([
            'business_id' => $business->id,
            'name' => 'Burgers',
        ]);
        $item = MenuItem::create([
            'business_id' => $business->id,
            'category_id' => $category->id,
            'name' => 'Zinger Burger',
            'price' => 650,
            'is_available' => true,
        ]);

        $cartService = app(RestaurantCartService::class);
        $cart = $cartService->getOrCreateCart($business->id, (string) $conversation->id);
        $cart->update(['customer_id' => $customer->id]);
        $cartService->addItem($cart, $item->id, 1);

        $msg0 = Message::create([
            'business_id' => $business->id,
            'conversation_id' => $conversation->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => 'House 12, Latifabad Unit 7',
            'status' => 'received',
        ]);

        $conversation->update([
            'metadata' => array_merge($conversation->metadata ?? [], [
                'delivery_address_state' => [
                    'business_id' => (string) $business->id,
                    'conversation_id' => (string) $conversation->id,
                    'cart_id' => (string) $cart->id,
                    'address' => $customer->delivery_address,
                    'source' => 'current_customer_text',
                    'source_message_id' => (string) $msg0->id,
                ],
            ]),
        ]);

        // Put conversation in pending payment selection state
        app(CustomerChoiceGrounder::class)->storePendingPaymentSelection(
            $conversation,
            app(BusinessPaymentMethodService::class)->getEnabledMethods($business)
        );

        // Restrict business
        app(CommercialAccountLimitService::class)->update($business->id, [
            'account_limit_minor' => 6000000,
            'reason' => 'Limit setup',
        ], (string) $admin->id);
        $this->createFinalizedStatement($business, 6500000);
        app(CommercialAccountRestrictionService::class)->update($business->id, [
            'restricted' => true,
            'reason' => 'Over limit restriction',
        ], (string) $admin->id);

        $incoming = Message::create([
            'business_id' => $business->id,
            'conversation_id' => $conversation->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => 'cash',
            'message_type' => 'text',
            'status' => 'received',
            'created_at' => now()->subSeconds(5),
        ]);

        $failingEngine = new class implements ChatbotEngine
        {
            public function respond(Conversation $conversation, Message $message, array $options = []): array
            {
                throw new \RuntimeException('AI Engine must not be called on deterministic path');
            }
        };

        (new ProcessConversationMessage($conversation->id, $incoming->id))->handle($failingEngine);

        $incomingConfirm = Message::create([
            'business_id' => $business->id,
            'conversation_id' => $conversation->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => 'ji order confirm kar do',
            'message_type' => 'text',
            'status' => 'received',
            'created_at' => now()->addSeconds(2),
        ]);

        (new ProcessConversationMessage($conversation->id, $incomingConfirm->id))->handle($failingEngine);

        // Outbound deterministic reply
        $reply = Message::where('conversation_id', $conversation->id)
            ->where('direction', 'outbound')
            ->latest('id')
            ->first();

        $this->assertNotNull($reply);
        $this->assertSame('New online orders are temporarily unavailable for this restaurant. Please contact the restaurant directly.', $reply->content);
        $this->assertSame('ordering_temporarily_unavailable', $reply->metadata['intent'] ?? null);
        $this->assertTrue((bool) ($reply->metadata['is_deterministic'] ?? false));

        // Assert NO order_created message was created
        $this->assertFalse(Message::where('conversation_id', $conversation->id)->where('metadata->intent', 'order_created')->exists());

        // Assert NO order created
        $this->assertSame(0, RestaurantOrder::count());

        // Assert cart remains active
        $this->assertSame('active', $cart->fresh()->status);
    }

    public function test_process_conversation_message_idempotent_replay_returns_existing_order_and_does_not_send_unavailable(): void
    {
        $admin = User::factory()->create(['is_superadmin' => true]);
        $business = $this->createBusiness();
        $business->update([
            'metadata' => array_merge($business->metadata ?? [], [
                'delivery_enabled' => true,
                'pickup_enabled' => false,
            ]),
        ]);

        $customer = Customer::create([
            'business_id' => $business->id,
            'name' => 'Deterministic Customer',
            'phone' => '+923009876543',
            'delivery_address' => 'House 12, Latifabad Unit 7',
        ]);

        $conversation = Conversation::create([
            'business_id' => $business->id,
            'customer_id' => $customer->id,
            'channel' => 'test',
            'handling_mode' => 'ai',
            'metadata' => ['delivery_address' => $customer->delivery_address],
        ]);

        $category = MenuCategory::create([
            'business_id' => $business->id,
            'name' => 'Burgers',
        ]);
        $item = MenuItem::create([
            'business_id' => $business->id,
            'category_id' => $category->id,
            'name' => 'Zinger Burger',
            'price' => 650,
            'is_available' => true,
        ]);

        $cartService = app(RestaurantCartService::class);
        $cart = $cartService->getOrCreateCart($business->id, (string) $conversation->id);
        $cart->update(['customer_id' => $customer->id]);
        $cartService->addItem($cart, $item->id, 1);

        $msg0 = Message::create([
            'business_id' => $business->id,
            'conversation_id' => $conversation->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => 'House 12, Latifabad Unit 7',
            'status' => 'received',
        ]);

        $conversation->update([
            'metadata' => array_merge($conversation->metadata ?? [], [
                'delivery_address_state' => [
                    'business_id' => (string) $business->id,
                    'conversation_id' => (string) $conversation->id,
                    'cart_id' => (string) $cart->id,
                    'address' => $customer->delivery_address,
                    'source' => 'current_customer_text',
                    'source_message_id' => (string) $msg0->id,
                ],
            ]),
        ]);

        // Put conversation in pending payment selection state
        app(CustomerChoiceGrounder::class)->storePendingPaymentSelection(
            $conversation,
            app(BusinessPaymentMethodService::class)->getEnabledMethods($business)
        );

        $failingEngine = new class implements ChatbotEngine
        {
            public function respond(Conversation $conversation, Message $message, array $options = []): array
            {
                throw new \RuntimeException('AI Engine must not be called on deterministic path');
            }
        };

        // 1. Place order while UNRESTRICTED
        $incoming1 = Message::create([
            'business_id' => $business->id,
            'conversation_id' => $conversation->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => 'cash',
            'message_type' => 'text',
            'status' => 'received',
            'created_at' => now()->subSeconds(5),
        ]);
        (new ProcessConversationMessage($conversation->id, $incoming1->id))->handle($failingEngine);

        $incoming1Confirm = Message::create([
            'business_id' => $business->id,
            'conversation_id' => $conversation->id,
            'direction' => 'inbound',
            'sender_type' => 'customer',
            'content' => 'ji order confirm kar do',
            'message_type' => 'text',
            'status' => 'received',
            'created_at' => now()->addSeconds(2),
        ]);
        (new ProcessConversationMessage($conversation->id, $incoming1Confirm->id))->handle($failingEngine);

        $this->assertSame(1, RestaurantOrder::count());

        // 2. Now RESTRICT business
        app(CommercialAccountLimitService::class)->update($business->id, [
            'account_limit_minor' => 6000000,
            'reason' => 'Limit setup',
        ], (string) $admin->id);
        $this->createFinalizedStatement($business, 6500000);
        app(CommercialAccountRestrictionService::class)->update($business->id, [
            'restricted' => true,
            'reason' => 'Over limit restriction',
        ], (string) $admin->id);

        $conversation->refresh();
        $pendingConfirmation = $conversation->metadata['pending_order_confirmation'] ?? null;
        if (is_array($pendingConfirmation)) {
            $pendingConfirmation['state'] = \App\Domain\AI\Services\OrderConfirmationGuard::STATE_AWAITING;
            $conversation->update([
                'metadata' => array_merge($conversation->metadata ?? [], [
                    'pending_order_confirmation' => $pendingConfirmation,
                    'pending_clarification' => null,
                ]),
            ]);
        }
        $cart->refresh();
        $cart->update(['status' => 'active']);

        // 3. Replay checkout confirmation message
        (new ProcessConversationMessage($conversation->id, $incoming1Confirm->id))->handle($failingEngine);

        // Order count must not increase
        $this->assertSame(1, RestaurantOrder::count());

        // Must NOT have sent unavailable message
        $this->assertFalse(
            Message::where('conversation_id', $conversation->id)
                ->where('metadata->intent', 'ordering_temporarily_unavailable')
                ->exists()
        );
    }

    public function test_superadmin_auth_route_protection(): void
    {
        $admin = User::factory()->create(['is_superadmin' => true]);
        $owner = User::factory()->create(['is_superadmin' => false]);
        $business = $this->createBusiness();
        BusinessMember::create(['business_id' => $business->id, 'user_id' => $owner->id, 'role' => 'owner', 'is_active' => true]);

        // Unauthenticated => 401
        $this->patchJson("/api/v1/superadmin/commercial-billing/businesses/{$business->id}/restriction", [
            'restricted' => true,
            'reason' => 'Unauthenticated attempt',
        ])->assertUnauthorized();

        // Authenticated non-superadmin (owner) => 403 Forbidden
        $this->actingAs($owner)->patchJson("/api/v1/superadmin/commercial-billing/businesses/{$business->id}/restriction", [
            'restricted' => true,
            'reason' => 'Owner attempt',
        ])->assertForbidden();

        // SuperAdmin can reach the route (will get domain 422 because limit not configured, but reaches endpoint)
        $res = $this->actingAs($admin)->patchJson("/api/v1/superadmin/commercial-billing/businesses/{$business->id}/restriction", [
            'restricted' => true,
            'reason' => 'SuperAdmin test',
        ]);
        $this->assertSame(422, $res->status());
        $this->assertSame('COMMERCIAL_ACCOUNT_LIMIT_NOT_CONFIGURED: Cannot restrict an account without a configured account limit.', $res->json('message'));
    }

    private function createBusiness(string $currency = 'PKR'): Business
    {
        $business = Business::create([
            'name' => 'Restriction Test '.uniqid(),
            'slug' => 'restriction-test-'.uniqid(),
            'type' => 'restaurant',
            'phone' => '+923001234567',
            'currency' => $currency,
            'plan' => 'Business',
            'is_active' => true,
            'approval_status' => 'approved',
            'metadata' => [
                'delivery_fee' => 0.0,
                'accept_orders_when_closed' => true,
                'payment_settings' => [
                    'cod_enabled' => true,
                    'default_payment_method' => 'cod',
                ],
                'table_ordering' => [
                    'enabled' => true,
                    'auto_confirm' => true,
                    'tables' => ['1', '2', '3'],
                ],
                'delivery_pricing' => [
                    'zones' => [
                        [
                            'name' => 'Default Zone',
                            'fee' => 0,
                            'min_order' => 0,
                        ],
                    ],
                ],
            ],
        ]);
        $this->provisionPayPerOrderContract($business);

        return $business;
    }

    private function setupStorefrontTableOrdering(Business $business): void
    {
        $business->update([
            'metadata' => array_merge($business->metadata ?? [], [
                'table_ordering' => [
                    'enabled' => true,
                    'auto_confirm' => true,
                    'tables' => ['1', '2', '3'],
                ],
            ]),
        ]);
    }

    private function createFinalizedStatement(Business $business, int $amountMinor): BusinessBillingStatement
    {
        $end = now()->subDays($this->periodOffset++ * 3)->startOfDay();
        $start = $end->copy()->subDay();
        $statement = app(CommercialStatementService::class)->generateDraft($business->id, $start, $end, 'admin-setup');
        app(CommercialAdjustmentService::class)->add($business->id, [
            'business_billing_statement_id' => $statement->id,
            'amount_minor' => $amountMinor,
            'adjustment_type' => 'correction',
            'currency' => $business->currency,
            'reason' => 'Restriction test fixture',
        ]);

        return app(CommercialStatementService::class)->finalize($statement, 'admin-setup', 'Test close');
    }
}
