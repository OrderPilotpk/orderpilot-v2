<?php

namespace Tests\Feature;

use App\Domain\Restaurant\Services\RestaurantOrderActionService;
use App\Enums\BusinessMemberRole;
use App\Jobs\CommercialOrderBillingJob;
use App\Jobs\SendWhatsAppMessage;
use App\Models\Business;
use App\Models\BusinessMember;
use App\Models\BusinessStorefrontDomain;
use App\Models\Customer;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\RestaurantOrder;
use App\Models\RestaurantOrderStatusEvent;
use App\Models\User;
use App\Support\OrderTrackingToken;
use App\Support\TableToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class RestaurantOrdersStatusPolicyTest extends TestCase
{
    use RefreshDatabase;

    private Business $business;
    private User $ownerUser;
    private User $managerUser;
    private User $operatorUser;
    private Customer $customer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->business = Business::create([
            'name' => 'Pizza House',
            'slug' => 'pizza-house',
            'type' => 'restaurant',
            'status' => 'active',
            'is_active' => true,
            'plan' => 'Business',
            'commercial_billing_status' => 'active',
            'metadata' => [
                'table_ordering' => [
                    'enabled' => true,
                    'tables' => ['01', '07'],
                    'auto_confirm' => true,
                    'token_versions' => ['01' => 1, '07' => 1],
                ],
            ],
        ]);

        $this->ownerUser = User::factory()->create();
        $this->managerUser = User::factory()->create();
        $this->operatorUser = User::factory()->create();

        BusinessMember::create([
            'business_id' => $this->business->id,
            'user_id' => $this->ownerUser->id,
            'role' => BusinessMemberRole::OWNER->value,
            'is_active' => true,
        ]);

        BusinessMember::create([
            'business_id' => $this->business->id,
            'user_id' => $this->managerUser->id,
            'role' => BusinessMemberRole::MANAGER->value,
            'is_active' => true,
        ]);

        BusinessMember::create([
            'business_id' => $this->business->id,
            'user_id' => $this->operatorUser->id,
            'role' => BusinessMemberRole::OPERATOR->value,
            'is_active' => true,
        ]);

        $this->customer = Customer::create([
            'business_id' => $this->business->id,
            'name' => 'Ali Khan',
            'phone' => '+923001234567',
        ]);
    }

    private function createOrder(array $attributes = []): RestaurantOrder
    {
        return RestaurantOrder::create(array_merge([
            'business_id' => $this->business->id,
            'order_number' => 'OP-'.rand(1000, 9999),
            'customer_id' => $this->customer->id,
            'status' => 'new',
            'fulfillment_type' => 'delivery',
            'payment_method' => 'cod',
            'payment_status' => 'pending',
            'subtotal' => 1000,
            'delivery_fee' => 100,
            'discount' => 0,
            'total' => 1100,
            'placed_at' => now(),
            'source' => 'whatsapp',
        ], $attributes));
    }

    public function test_new_to_confirmed_works(): void
    {
        $order = $this->createOrder(['status' => 'new']);

        $response = $this->actingAs($this->operatorUser)
            ->postJson("/api/v1/restaurant/orders/{$order->id}/confirm");

        $response->assertOk();
        $this->assertEquals('confirmed', $order->fresh()->status);
        $this->assertDatabaseHas('restaurant_order_status_events', [
            'order_id' => $order->id,
            'from_status' => 'new',
            'to_status' => 'confirmed',
            'action' => 'confirm',
            'actor_id' => $this->operatorUser->id,
        ]);
    }

    public function test_pending_to_confirmed_works(): void
    {
        $order = $this->createOrder(['status' => 'pending']);

        $response = $this->actingAs($this->operatorUser)
            ->postJson("/api/v1/restaurant/orders/{$order->id}/confirm");

        $response->assertOk();
        $this->assertEquals('confirmed', $order->fresh()->status);
    }

    public function test_unverified_manual_online_confirm_blocked(): void
    {
        $order = $this->createOrder([
            'status' => 'new',
            'payment_method' => 'easypaisa',
            'payment_status' => 'verification_pending',
        ]);

        $response = $this->actingAs($this->operatorUser)
            ->postJson("/api/v1/restaurant/orders/{$order->id}/confirm");

        $response->assertStatus(422)
            ->assertJsonPath('error.code', 'PAYMENT_UNVERIFIED_STATUS_ADVANCE_BLOCKED');
        $this->assertEquals('new', $order->fresh()->status);
    }

    public function test_rejected_payment_confirm_blocked(): void
    {
        $order = $this->createOrder([
            'status' => 'new',
            'payment_method' => 'easypaisa',
            'payment_status' => 'rejected',
        ]);

        $response = $this->actingAs($this->operatorUser)
            ->postJson("/api/v1/restaurant/orders/{$order->id}/confirm");

        $response->assertStatus(422);
        $this->assertEquals('new', $order->fresh()->status);
    }

    public function test_failed_manual_online_payment_blocks_every_status_advancement(): void
    {
        $new = $this->createOrder(['status' => 'new', 'payment_method' => 'easypaisa', 'payment_status' => 'failed']);
        $confirmed = $this->createOrder(['status' => 'confirmed', 'payment_method' => 'easypaisa', 'payment_status' => 'failed']);
        $preparing = $this->createOrder(['status' => 'preparing', 'payment_method' => 'easypaisa', 'payment_status' => 'failed']);
        $ready = $this->createOrder(['status' => 'ready', 'payment_method' => 'easypaisa', 'payment_status' => 'failed']);

        foreach ([
            ["/api/v1/restaurant/orders/{$new->id}/confirm", 'new'],
            ["/api/v1/restaurant/orders/{$confirmed->id}/start-preparing", 'confirmed'],
            ["/api/v1/restaurant/orders/{$preparing->id}/mark-ready", 'preparing'],
            ["/api/v1/restaurant/orders/{$ready->id}/complete", 'ready'],
        ] as [$url, $status]) {
            $this->actingAs($this->operatorUser)->postJson($url)
                ->assertStatus(422)
                ->assertJsonPath('error.code', 'PAYMENT_UNVERIFIED_STATUS_ADVANCE_BLOCKED');
            $this->assertSame($status, RestaurantOrder::findOrFail(explode('/', $url)[5])->status);
        }
    }

    public function test_confirmed_to_new_undo_works_under_valid_conditions(): void
    {
        $order = $this->createOrder(['status' => 'confirmed']);

        $response = $this->actingAs($this->managerUser)
            ->postJson("/api/v1/restaurant/orders/{$order->id}/unconfirm", [
                'reason' => 'Confirmed by mistake',
            ]);

        $response->assertOk();
        $this->assertEquals('new', $order->fresh()->status);
        $this->assertDatabaseHas('restaurant_order_status_events', [
            'order_id' => $order->id,
            'from_status' => 'confirmed',
            'to_status' => 'new',
            'action' => 'unconfirm',
            'actor_id' => $this->managerUser->id,
            'reason' => 'Confirmed by mistake',
        ]);
    }

    public function test_undo_records_actor_and_reason(): void
    {
        $order = $this->createOrder(['status' => 'confirmed']);

        $this->actingAs($this->ownerUser)
            ->postJson("/api/v1/restaurant/orders/{$order->id}/unconfirm", [
                'reason' => 'Customer requested hold',
            ])->assertOk();

        $event = RestaurantOrderStatusEvent::where('order_id', $order->id)->where('action', 'unconfirm')->first();
        $this->assertNotNull($event);
        $this->assertEquals($this->ownerUser->id, $event->actor_id);
        $this->assertEquals('Customer requested hold', $event->reason);
    }

    public function test_preparing_to_new_undo_blocked(): void
    {
        $order = $this->createOrder(['status' => 'preparing']);

        $response = $this->actingAs($this->managerUser)
            ->postJson("/api/v1/restaurant/orders/{$order->id}/unconfirm", [
                'reason' => 'Mistake',
            ]);

        $response->assertStatus(422)
            ->assertJsonPath('error.code', 'UNCONFIRM_NOT_ALLOWED');
        $this->assertEquals('preparing', $order->fresh()->status);
    }

    public function test_ready_to_new_undo_blocked(): void
    {
        $order = $this->createOrder(['status' => 'ready']);

        $response = $this->actingAs($this->managerUser)
            ->postJson("/api/v1/restaurant/orders/{$order->id}/unconfirm", [
                'reason' => 'Mistake',
            ]);

        $response->assertStatus(422)
            ->assertJsonPath('error.code', 'UNCONFIRM_NOT_ALLOWED');
        $this->assertEquals('ready', $order->fresh()->status);
    }

    public function test_confirmed_to_preparing_works(): void
    {
        $order = $this->createOrder(['status' => 'confirmed']);

        $response = $this->actingAs($this->operatorUser)
            ->postJson("/api/v1/restaurant/orders/{$order->id}/start-preparing");

        $response->assertOk();
        $this->assertEquals('preparing', $order->fresh()->status);
        $this->assertDatabaseHas('restaurant_order_status_events', [
            'order_id' => $order->id,
            'action' => 'start_preparing',
        ]);
    }

    public function test_preparing_to_ready_works(): void
    {
        $order = $this->createOrder(['status' => 'preparing']);

        $response = $this->actingAs($this->operatorUser)
            ->postJson("/api/v1/restaurant/orders/{$order->id}/mark-ready");

        $response->assertOk();
        $this->assertEquals('ready', $order->fresh()->status);
        $this->assertDatabaseHas('restaurant_order_status_events', [
            'order_id' => $order->id,
            'action' => 'mark_ready',
        ]);
    }

    public function test_explicit_command_api_does_not_allow_skipping_new_to_ready(): void
    {
        $order = $this->createOrder(['status' => 'new']);

        $response = $this->actingAs($this->operatorUser)
            ->postJson("/api/v1/restaurant/orders/{$order->id}/mark-ready");

        $response->assertStatus(422)
            ->assertJsonPath('error.code', 'SEQUENTIAL_WORKFLOW_VIOLATION');
        $this->assertEquals('new', $order->fresh()->status);
    }

    public function test_dine_in_cash_unpaid_ready_order_can_be_completed_because_completed_means_served(): void
    {
        Queue::fake([CommercialOrderBillingJob::class, SendWhatsAppMessage::class]);

        $order = $this->createOrder([
            'status' => 'ready',
            'fulfillment_type' => 'dine_in',
            'payment_method' => 'cod',
            'payment_status' => 'pending',
            'table_number' => '07',
        ]);

        $response = $this->actingAs($this->operatorUser)
            ->postJson("/api/v1/restaurant/orders/{$order->id}/complete");

        $response->assertOk()->assertJsonPath('data.status', 'completed');
        $fresh = $order->fresh();
        $this->assertEquals('completed', $fresh->status);
        $this->assertEquals('pending', $fresh->payment_status);
        $this->assertNotNull($fresh->completed_at);
        $this->assertNull($fresh->payment_verified_at);
    }

    public function test_unpaid_non_dine_in_cod_order_completion_is_unaffected_by_the_table_rule(): void
    {
        Queue::fake([CommercialOrderBillingJob::class, SendWhatsAppMessage::class]);

        $order = $this->createOrder([
            'status' => 'ready',
            'fulfillment_type' => 'delivery',
            'payment_method' => 'cod',
            'payment_status' => 'pending',
        ]);

        $this->actingAs($this->operatorUser)
            ->postJson("/api/v1/restaurant/orders/{$order->id}/complete")
            ->assertOk();
        $this->assertEquals('pending', $order->fresh()->payment_status);

        // Cash settlement stays a dine-in cash feature only.
        $this->actingAs($this->operatorUser)
            ->postJson("/api/v1/restaurant/orders/{$order->id}/settle-cash")
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'CASH_SETTLEMENT_NOT_ALLOWED');
    }

    public function test_settle_cash_on_an_already_completed_dine_in_order_marks_it_paid_once(): void
    {
        Queue::fake([CommercialOrderBillingJob::class, SendWhatsAppMessage::class]);

        $order = $this->createOrder([
            'status' => 'completed',
            'completed_at' => now()->subMinutes(10),
            'fulfillment_type' => 'dine_in',
            'payment_method' => 'cod',
            'payment_status' => 'pending',
            'table_number' => '07',
        ]);
        $completedAt = $order->fresh()->completed_at->toISOString();

        $this->actingAs($this->operatorUser)->postJson("/api/v1/restaurant/orders/{$order->id}/settle-cash")->assertOk()
            ->assertJsonPath('data.paymentStatus', 'paid')->assertJsonPath('data.status', 'completed');
        $verifiedAt = $order->fresh()->payment_verified_at->toISOString();
        $this->actingAs($this->operatorUser)->postJson("/api/v1/restaurant/orders/{$order->id}/settle-cash")->assertOk();

        $fresh = $order->fresh();
        $this->assertSame($verifiedAt, $fresh->payment_verified_at->toISOString());
        $this->assertSame($completedAt, $fresh->completed_at->toISOString());
        $this->assertSame(1, $fresh->statusEvents()->where('action', 'settle_cash')->count());
        // Completing already happened: settling must not queue a second commission run.
        Queue::assertNothingPushed();
    }

    public function test_dine_in_cash_settlement_followed_by_completion_succeeds(): void
    {
        Queue::fake([CommercialOrderBillingJob::class, SendWhatsAppMessage::class]);

        $order = $this->createOrder([
            'status' => 'ready',
            'fulfillment_type' => 'dine_in',
            'payment_method' => 'cash',
            'payment_status' => 'pending',
            'table_number' => '07',
        ]);

        // Settle cash
        $settleResponse = $this->actingAs($this->operatorUser)
            ->postJson("/api/v1/restaurant/orders/{$order->id}/settle-cash");
        $settleResponse->assertOk();
        $this->assertEquals('paid', $order->fresh()->payment_status);

        // Now complete
        $completeResponse = $this->actingAs($this->operatorUser)
            ->postJson("/api/v1/restaurant/orders/{$order->id}/complete");
        $completeResponse->assertOk();
        $fresh = $order->fresh();
        $this->assertEquals('completed', $fresh->status);
        $this->assertNotNull($fresh->completed_at);
        Queue::assertPushed(CommercialOrderBillingJob::class);
    }

    public function test_cancelled_order_remains_terminal_and_cannot_be_completed_or_unconfirmed(): void
    {
        $order = $this->createOrder(['status' => 'cancelled']);

        $this->actingAs($this->ownerUser)
            ->postJson("/api/v1/restaurant/orders/{$order->id}/complete")
            ->assertStatus(422);

        $this->actingAs($this->ownerUser)
            ->postJson("/api/v1/restaurant/orders/{$order->id}/unconfirm", ['reason' => 'undo'])
            ->assertStatus(422);

        $this->assertEquals('cancelled', $order->fresh()->status);
    }

    public function test_cancellation_reason_is_required_and_persisted(): void
    {
        $order = $this->createOrder(['status' => 'confirmed']);

        // Empty reason rejected
        $this->actingAs($this->operatorUser)
            ->postJson("/api/v1/restaurant/orders/{$order->id}/cancel", ['reason' => '   '])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'REASON_REQUIRED');

        // Valid reason accepted
        $response = $this->actingAs($this->operatorUser)
            ->postJson("/api/v1/restaurant/orders/{$order->id}/cancel", [
                'reason' => 'Item unavailable',
            ]);

        $response->assertOk();
        $fresh = $order->fresh();
        $this->assertEquals('cancelled', $fresh->status);
        $this->assertNotNull($fresh->cancelled_at);
        $this->assertEquals($this->operatorUser->id, $fresh->cancelled_by);
        $this->assertEquals('Item unavailable', $fresh->cancellation_reason);
    }

    public function test_paid_cancellation_does_not_silently_mutate_payment(): void
    {
        $order = $this->createOrder([
            'status' => 'confirmed',
            'payment_method' => 'easypaisa',
            'payment_status' => 'paid',
        ]);

        $this->actingAs($this->managerUser)
            ->postJson("/api/v1/restaurant/orders/{$order->id}/cancel", [
                'reason' => 'Customer requested cancellation',
            ])->assertOk();

        $fresh = $order->fresh();
        $this->assertEquals('cancelled', $fresh->status);
        // payment_status remains paid (refund warning in UI, no auto-refund)
        $this->assertEquals('paid', $fresh->payment_status);
    }

    public function test_role_policy_enforcement(): void
    {
        $confirmedOrder = $this->createOrder(['status' => 'confirmed']);

        // Operator cannot unconfirm
        $this->actingAs($this->operatorUser)
            ->postJson("/api/v1/restaurant/orders/{$confirmedOrder->id}/unconfirm", ['reason' => 'undo'])
            ->assertStatus(403);

        // Operator cannot cancel a paid order
        $paidOrder = $this->createOrder([
            'status' => 'confirmed',
            'payment_status' => 'paid',
        ]);
        $this->actingAs($this->operatorUser)
            ->postJson("/api/v1/restaurant/orders/{$paidOrder->id}/cancel", ['reason' => 'cancel'])
            ->assertStatus(403);

        // Manager can cancel paid order
        $this->actingAs($this->managerUser)
            ->postJson("/api/v1/restaurant/orders/{$paidOrder->id}/cancel", ['reason' => 'cancel'])
            ->assertStatus(200);
    }

    public function test_tenant_isolation_preserved(): void
    {
        $otherBusiness = Business::create([
            'name' => 'Burger Joint',
            'slug' => 'burger-joint',
            'type' => 'restaurant',
            'status' => 'active',
        ]);
        $otherOrder = RestaurantOrder::create([
            'business_id' => $otherBusiness->id,
            'order_number' => 'OP-9999',
            'customer_id' => $this->customer->id,
            'status' => 'new',
            'subtotal' => 500,
            'total' => 500,
            'placed_at' => now(),
        ]);

        // Attempting to confirm another business's order returns 404
        $this->actingAs($this->ownerUser)
            ->postJson("/api/v1/restaurant/orders/{$otherOrder->id}/confirm")
            ->assertStatus(404);
    }

    public function test_idempotent_actions_safe_and_do_not_duplicate_side_effects(): void
    {
        Queue::fake([CommercialOrderBillingJob::class, SendWhatsAppMessage::class]);

        $order = $this->createOrder([
            'status' => 'ready',
            'fulfillment_type' => 'pickup',
            'payment_status' => 'paid',
        ]);

        // First completion
        $this->actingAs($this->operatorUser)
            ->postJson("/api/v1/restaurant/orders/{$order->id}/complete")
            ->assertOk();

        $firstCompletedAt = $order->fresh()->completed_at;
        Queue::assertPushed(CommercialOrderBillingJob::class, 1);

        // Second completion (retry)
        $this->actingAs($this->operatorUser)
            ->postJson("/api/v1/restaurant/orders/{$order->id}/complete")
            ->assertOk();

        // Must NOT dispatch second commercial billing job or overwrite completed_at
        Queue::assertPushed(CommercialOrderBillingJob::class, 1);
        $this->assertEquals($firstCompletedAt->toISOString(), $order->fresh()->completed_at->toISOString());
    }

    public function test_legacy_generic_status_endpoint_compatibility_preserved(): void
    {
        $order = $this->createOrder(['status' => 'new']);

        $response = $this->actingAs($this->ownerUser)
            ->patchJson("/api/v1/restaurant/orders/{$order->id}/status", [
                'status' => 'confirmed',
            ]);

        $response->assertOk();
        $this->assertEquals('confirmed', $order->fresh()->status);
    }

    public function test_table_qr_orders_always_start_new_and_require_explicit_confirmation(): void
    {
        $category = MenuCategory::create([
            'business_id' => $this->business->id,
            'name' => 'Burgers',
        ]);
        $item = MenuItem::create([
            'business_id' => $this->business->id,
            'category_id' => $category->id,
            'name' => 'Classic Burger',
            'price' => 500,
            'is_available' => true,
        ]);

        $token = TableToken::generate($this->business->id, '07', 1);

        $response = $this->postJson("/api/v1/storefront/{$this->business->slug}/orders", [
            'fulfillment_type' => 'dine_in',
            'table_number' => '07',
            'table_token' => $token,
            'customer_name' => 'Dine-in Guest',
            'customer_phone' => '+923001234567',
            'items' => [
                [
                    'menu_item_id' => $item->id,
                    'name' => 'Classic Burger',
                    'price' => 500,
                    'quantity' => 1,
                ],
            ],
            'payment_method' => 'cod',
        ]);

        $response->assertStatus(201)
            ->assertJsonPath('data.status', 'new');
        $order = RestaurantOrder::findOrFail($response->json('data.id'));
        $this->assertSame('new', $order->status);

        $this->actingAs($this->operatorUser)
            ->postJson("/api/v1/restaurant/orders/{$order->id}/confirm")
            ->assertOk();
        $this->assertSame('confirmed', $order->fresh()->status);
    }

    public function test_legacy_generic_status_endpoint_cannot_skip_sequential_workflow(): void
    {
        $order = $this->createOrder(['status' => 'new']);

        $this->actingAs($this->ownerUser)
            ->patchJson("/api/v1/restaurant/orders/{$order->id}/status", ['status' => 'preparing'])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'SEQUENTIAL_WORKFLOW_VIOLATION');
        $this->assertSame('new', $order->fresh()->status);

        $this->actingAs($this->ownerUser)
            ->patchJson("/api/v1/restaurant/orders/{$order->id}/status", ['status' => 'ready'])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'SEQUENTIAL_WORKFLOW_VIOLATION');
        $this->assertSame('new', $order->fresh()->status);

        $this->actingAs($this->ownerUser)
            ->patchJson("/api/v1/restaurant/orders/{$order->id}/status", ['status' => 'confirmed'])
            ->assertOk();
        $this->assertSame('confirmed', $order->fresh()->status);
    }

    public function test_custom_domain_storefront_qr_behavior_remains_functional(): void
    {
        $domain = BusinessStorefrontDomain::create([
            'business_id' => $this->business->id,
            'hostname' => 'order.pizzahouse.pk',
            'status' => BusinessStorefrontDomain::STATUS_ACTIVE,
            'is_active' => true,
            'is_primary' => true,
            'is_verified' => true,
            'verified_at' => now(),
        ]);

        // Resolve host with X-Storefront-Host header
        $response = $this->withHeaders(['X-Storefront-Host' => 'order.pizzahouse.pk'])
            ->getJson('/api/v1/storefront/resolve');

        $response->assertOk()
            ->assertJsonPath('data.slug', 'pizza-house');
    }

    public function test_operator_cannot_verify_payment_while_owner_and_manager_can(): void
    {
        $order1 = $this->createOrder([
            'status' => 'new',
            'payment_method' => 'bank_transfer',
            'payment_status' => 'verification_pending',
            'payment_receipt_path' => 'receipts/test_receipt1.jpg',
        ]);

        // Operator is forbidden (403)
        $this->actingAs($this->operatorUser)
            ->postJson("/api/v1/restaurant/orders/{$order1->id}/verify-payment")
            ->assertStatus(403);

        // Manager is allowed (200)
        $this->actingAs($this->managerUser)
            ->postJson("/api/v1/restaurant/orders/{$order1->id}/verify-payment")
            ->assertOk();

        $this->assertEquals('paid', $order1->fresh()->payment_status);

        $order2 = $this->createOrder([
            'status' => 'new',
            'payment_method' => 'bank_transfer',
            'payment_status' => 'verification_pending',
            'payment_receipt_path' => 'receipts/test_receipt2.jpg',
        ]);

        // Owner is allowed (200)
        $this->actingAs($this->ownerUser)
            ->postJson("/api/v1/restaurant/orders/{$order2->id}/verify-payment")
            ->assertOk();

        $this->assertEquals('paid', $order2->fresh()->payment_status);
    }

    public function test_generic_status_endpoint_cannot_bypass_cancellation_reason_and_paid_rbac(): void
    {
        $paidOrder = $this->createOrder([
            'status' => 'confirmed',
            'payment_method' => 'easypaisa',
            'payment_status' => 'paid',
        ]);

        // Operator cannot cancel paid order via generic status endpoint (403)
        $this->actingAs($this->operatorUser)
            ->patchJson("/api/v1/restaurant/orders/{$paidOrder->id}/status", [
                'status' => 'cancelled',
                'reason' => 'Operator trying to bypass',
            ])
            ->assertStatus(403);

        $this->assertEquals('confirmed', $paidOrder->fresh()->status);

        // Manager must provide a non-empty reason when cancelling via generic status endpoint
        $this->actingAs($this->managerUser)
            ->patchJson("/api/v1/restaurant/orders/{$paidOrder->id}/status", [
                'status' => 'cancelled',
                'reason' => '   ',
            ])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'REASON_REQUIRED');

        $this->assertEquals('confirmed', $paidOrder->fresh()->status);

        // Manager can cancel paid order with valid reason via generic status endpoint
        $this->actingAs($this->managerUser)
            ->patchJson("/api/v1/restaurant/orders/{$paidOrder->id}/status", [
                'status' => 'cancelled',
                'reason' => 'Manager approved refund/cancellation',
            ])
            ->assertOk();

        $fresh = $paidOrder->fresh();
        $this->assertEquals('cancelled', $fresh->status);
        $this->assertEquals('Manager approved refund/cancellation', $fresh->cancellation_reason);
    }
}
