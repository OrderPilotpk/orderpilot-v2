<?php

namespace Tests\Feature;

use App\Domain\Restaurant\Services\RestaurantOrderStateMachine;
use App\Jobs\SendWhatsAppMessage;
use App\Models\Business;
use App\Models\BusinessMember;
use App\Models\Conversation;
use App\Models\Customer;
use App\Models\RestaurantOrder;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class RestaurantOrderLifecycleTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Business $business;

    private Conversation $conversation;

    private Customer $customer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
        $this->business = Business::create([
            'name' => 'Lifecycle Restaurant',
            'slug' => 'lifecycle-restaurant',
            'type' => 'restaurant',
            'ai_enabled' => true,
        ]);
        BusinessMember::create([
            'business_id' => $this->business->id,
            'user_id' => $this->user->id,
            'role' => 'owner',
        ]);
        $this->customer = Customer::create([
            'business_id' => $this->business->id,
            'name' => 'Lifecycle Customer',
            'phone' => '+923001234567',
        ]);
        $this->conversation = Conversation::create([
            'business_id' => $this->business->id,
            'customer_id' => $this->customer->id,
            'channel' => 'whatsapp',
            'remote_jid' => '923001234567@s.whatsapp.net',
        ]);
    }

    public function test_state_machine_allows_forward_progress_and_cancellation_but_not_resurrection(): void
    {
        $this->assertFalse(RestaurantOrderStateMachine::canTransition('new', 'ready'));
        $this->assertFalse(RestaurantOrderStateMachine::canTransition('new', 'completed'));
        $this->assertFalse(RestaurantOrderStateMachine::canTransition('confirmed', 'completed'));
        $this->assertTrue(RestaurantOrderStateMachine::canTransition('confirmed', 'preparing'));
        $this->assertTrue(RestaurantOrderStateMachine::canTransition('preparing', 'ready'));
        $this->assertTrue(RestaurantOrderStateMachine::canTransition('ready', 'completed'));
        $this->assertTrue(RestaurantOrderStateMachine::canTransition('preparing', 'cancelled'));
        $this->assertFalse(RestaurantOrderStateMachine::canTransition('ready', 'new'));
        $this->assertFalse(RestaurantOrderStateMachine::canTransition('completed', 'preparing'));
        $this->assertFalse(RestaurantOrderStateMachine::canTransition('cancelled', 'confirmed'));
    }

    public function test_invalid_status_transition_does_not_mutate_or_notify(): void
    {
        Queue::fake();
        $order = $this->createOrder('ready');

        $response = $this->patchStatus($order, 'new');

        $response->assertStatus(422)
            ->assertJsonPath('error.code', 'UNCONFIRM_NOT_ALLOWED');
        $order->refresh();
        $this->assertSame('ready', $order->status);
        $this->assertNull($order->completed_at);
        $this->assertSame(0, $this->conversation->messages()->count());
        Queue::assertNothingPushed();
    }

    public function test_same_status_update_is_idempotent_without_duplicate_notification_or_timestamp_rewrite(): void
    {
        Queue::fake();
        $order = $this->createOrder('ready');

        $this->patchStatus($order, 'ready')->assertOk();
        $this->patchStatus($order, 'ready')->assertOk();

        $this->assertSame(0, $this->conversation->messages()->count());
        Queue::assertNothingPushed();
    }

    public function test_completed_order_is_terminal_and_completed_timestamp_is_preserved(): void
    {
        Queue::fake();
        $completedAt = Carbon::parse('2026-09-21 18:00:00');
        $order = $this->createOrder('completed', ['completed_at' => $completedAt]);

        $response = $this->patchStatus($order, 'preparing');

        $response->assertStatus(422);
        $order->refresh();
        $this->assertSame('completed', $order->status);
        $this->assertTrue($completedAt->equalTo($order->completed_at));
        $this->assertSame(0, $this->conversation->messages()->count());
        Queue::assertNothingPushed();
    }

    public function test_manual_verification_cannot_resurrect_cancelled_order(): void
    {
        Queue::fake();
        $order = $this->createOrder('cancelled', [
            'payment_status' => 'verification_pending',
            'payment_receipt_path' => 'private/receipt.jpg',
        ]);

        $response = $this->postPaymentAction($order, 'verify-payment');

        $response->assertStatus(422)
            ->assertJsonPath('error.code', 'PAYMENT_VERIFICATION_NOT_ALLOWED');
        $order->refresh();
        $this->assertSame('cancelled', $order->status);
        $this->assertSame('verification_pending', $order->payment_status);
        $this->assertNull($order->payment_verified_at);
        $this->assertSame(0, $this->conversation->messages()->count());
        Queue::assertNothingPushed();
    }

    public function test_completed_order_reject_payment_does_not_mutate_or_notify(): void
    {
        Queue::fake();
        $order = $this->createOrder('completed', [
            'payment_status' => 'verification_pending',
            'payment_receipt_path' => 'private/receipt.jpg',
            'completed_at' => now()->subHour(),
        ]);

        $response = $this->postPaymentAction($order, 'reject-payment', [
            'rejection_reason' => 'Unreadable receipt',
        ]);

        $response->assertStatus(422)
            ->assertJsonPath('error.code', 'PAYMENT_REJECTION_NOT_ALLOWED');
        $order->refresh();
        $this->assertSame('completed', $order->status);
        $this->assertSame('verification_pending', $order->payment_status);
        $this->assertNull($order->payment_rejected_at);
        $this->assertSame(0, $this->conversation->messages()->count());
        Queue::assertNothingPushed();
    }

    public function test_active_manual_payment_verification_confirms_new_order(): void
    {
        Queue::fake();
        $order = $this->createOrder('new', [
            'payment_method' => 'bank_transfer',
            'payment_status' => 'verification_pending',
            'payment_receipt_path' => 'private/receipt.jpg',
        ]);

        $response = $this->postPaymentAction($order, 'verify-payment');

        $response->assertOk();
        $order->refresh();
        $this->assertSame('confirmed', $order->status);
        $this->assertSame('paid', $order->payment_status);
        $this->assertNotNull($order->payment_verified_at);
        Queue::assertPushed(SendWhatsAppMessage::class);
    }

    public function test_manual_payment_verification_does_not_move_active_later_stage_back_to_confirmed(): void
    {
        Queue::fake();
        $order = $this->createOrder('preparing', [
            'payment_method' => 'bank_transfer',
            'payment_status' => 'verification_pending',
            'payment_receipt_path' => 'private/receipt.jpg',
        ]);

        $response = $this->postPaymentAction($order, 'verify-payment');

        $response->assertOk();
        $order->refresh();
        $this->assertSame('preparing', $order->status);
        $this->assertSame('paid', $order->payment_status);
    }

    private function createOrder(string $status, array $overrides = []): RestaurantOrder
    {
        return RestaurantOrder::create(array_merge([
            'business_id' => $this->business->id,
            'customer_id' => $this->customer->id,
            'conversation_id' => $this->conversation->id,
            'order_number' => 'OP-'.random_int(1000, 9999),
            'status' => $status,
            'fulfillment_type' => 'delivery',
            'subtotal' => 1000,
            'delivery_fee' => 100,
            'discount' => 0,
            'total' => 1100,
            'payment_method' => 'bank_transfer',
            'payment_status' => 'pending',
            'placed_at' => now(),
        ], $overrides));
    }

    public function test_order_list_respects_limit_parameter(): void
    {
        for ($i = 0; $i < 10; $i++) {
            $this->createOrder('new', ['order_number' => "OP-LIMIT-{$i}"]);
        }

        $response = $this->actingAs($this->user)
            ->withHeader('X-Business-Id', $this->business->id)
            ->getJson('/api/v1/restaurant/orders?limit=5');

        $response->assertStatus(200)
            ->assertJsonCount(5, 'data');
    }

    private function patchStatus(RestaurantOrder $order, string $status)
    {
        return $this->actingAs($this->user)
            ->withHeader('X-Business-Id', $this->business->id)
            ->patchJson("/api/v1/restaurant/orders/{$order->id}/status", ['status' => $status]);
    }

    private function postPaymentAction(RestaurantOrder $order, string $action, array $payload = [])
    {
        return $this->actingAs($this->user)
            ->withHeader('X-Business-Id', $this->business->id)
            ->postJson("/api/v1/restaurant/orders/{$order->id}/{$action}", $payload);
    }
}
