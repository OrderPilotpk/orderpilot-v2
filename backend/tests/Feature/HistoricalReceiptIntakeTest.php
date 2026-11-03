<?php

namespace Tests\Feature;

use App\Domain\Agent\Restaurant\PaymentReceiptIntake;
use App\Domain\AI\Contracts\ChatbotEngine;
use App\Domain\Restaurant\Services\RestaurantOrderActionService;
use App\Domain\Restaurant\Services\RestaurantOrderService;
use App\Models\Business;
use App\Models\BusinessMember;
use App\Models\Conversation;
use App\Models\Customer;
use App\Models\Message;
use App\Models\RestaurantOrder;
use App\Models\User;
use App\Jobs\ProcessConversationMessage;
use App\Services\BusinessPaymentMethodService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Tests\TestCase;

/**
 * Orders stored with historical digital codes (any case, stray spaces) and a historical
 * 'pending' status: the customer is asked for a receipt, both intakes accept it for the
 * customer's own order only, and staff can verify it afterwards.
 */
class HistoricalReceiptIntakeTest extends TestCase
{
    use RefreshDatabase;

    private const JPEG = "\xFF\xD8\xFF\xE0\x00\x10JFIF\x00historical-receipt";

    private Business $business;

    private Customer $customer;

    private Conversation $conversation;

    private User $owner;

    /** @var array<int, string> */
    private array $files = [];

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();

        [$this->business, $this->customer, $this->conversation] = $this->tenant('historical-receipts');
        $this->owner = User::factory()->create();
        BusinessMember::create(['business_id' => $this->business->id, 'user_id' => $this->owner->id, 'role' => 'owner', 'is_active' => true]);
    }

    protected function tearDown(): void
    {
        foreach ($this->files as $file) {
            @unlink($file);
        }
        parent::tearDown();
    }

    /** @return array{0: Business, 1: Customer, 2: Conversation} */
    private function tenant(string $slug, string $phone = '+923001230000'): array
    {
        $business = Business::create(['name' => $slug, 'slug' => $slug, 'type' => 'restaurant', 'plan' => 'Pro', 'ai_enabled' => true, 'is_active' => true,
            'metadata' => ['payment_settings' => ['cod_enabled' => true]]]);
        $customer = Customer::create(['business_id' => $business->id, 'name' => 'Historical Customer', 'phone' => $phone]);
        $conversation = Conversation::create(['business_id' => $business->id, 'customer_id' => $customer->id, 'channel' => 'whatsapp', 'handling_mode' => 'ai']);

        return [$business, $customer, $conversation];
    }

    private function order(string $method, string $paymentStatus = 'pending', array $extra = [], ?array $owner = null): RestaurantOrder
    {
        [$business, $customer, $conversation] = $owner ?? [$this->business, $this->customer, $this->conversation];

        return RestaurantOrder::create(array_merge([
            'business_id' => $business->id,
            'customer_id' => $customer->id,
            'conversation_id' => $conversation->id,
            'order_number' => 'OP-H-'.Str::upper(Str::random(6)),
            'status' => 'new',
            'fulfillment_type' => 'pickup',
            'subtotal' => 900, 'delivery_fee' => 0, 'discount' => 0, 'total' => 900,
            'payment_method' => $method,
            'payment_status' => $paymentStatus,
            'placed_at' => now(),
        ], $extra));
    }

    private function receipt(?Conversation $conversation = null): Message
    {
        $conversation ??= $this->conversation;
        $relative = 'whatsapp_media/'.$conversation->business_id.'/'.Str::random(10).'.jpg';
        $absolute = storage_path('app/private/'.$relative);
        @mkdir(dirname($absolute), 0755, true);
        file_put_contents($absolute, self::JPEG);
        $this->files[] = $absolute;

        return Message::create([
            'business_id' => $conversation->business_id, 'conversation_id' => $conversation->id,
            'direction' => 'inbound', 'sender_type' => 'customer', 'content' => '📷 [Image Attachment]',
            'message_type' => 'image', 'status' => 'received', 'metadata' => ['media_path' => $relative, 'media_type' => 'image'],
        ]);
    }

    private function legacyReceive(Message $message): void
    {
        $engine = new class implements ChatbotEngine
        {
            public function respond(Conversation $conversation, Message $message, array $options = []): array
            {
                throw new \RuntimeException('A receipt is handled before the chatbot engine.');
            }
        };
        (new ProcessConversationMessage($message->conversation_id, $message->id))->handle($engine);
    }

    public function test_a_historical_pending_order_with_an_old_file_asks_for_the_receipt_instead_of_claiming_verification(): void
    {
        $order = $this->order('bank', 'pending', ['payment_receipt_path' => 'private/payment_receipts/old.jpg']);

        $this->assertSame(BusinessPaymentMethodService::RECEIPT_REQUIRED, BusinessPaymentMethodService::receiptState($order));
        $instruction = app(RestaurantOrderService::class)->formatForAi($order->fresh(), true)['instructions'];
        $this->assertStringContainsString('receipt/screenshot bhej dein', $instruction);
        $this->assertStringNotContainsString('already been received', $instruction);
        $this->assertStringNotContainsString('verifying', $instruction);

        // Staff genuinely cannot verify it yet, which is why the customer is asked to (re)send the receipt.
        try {
            app(RestaurantOrderActionService::class)->verifyPayment($order, $this->owner);
            $this->fail('A pending order was verified.');
        } catch (InvalidArgumentException $e) {
            $this->assertStringStartsWith('PAYMENT_VERIFICATION_NOT_ALLOWED', $e->getMessage());
        }
        $this->assertSame('pending', $order->fresh()->payment_status, 'Displaying the status never rewrites the order.');
    }

    public function test_kernel_intake_accepts_historical_codes_in_any_case_and_staff_can_then_verify(): void
    {
        foreach (['BANK', ' Bank ', ' MANUAL_ONLINE', 'Online '] as $code) {
            $order = $this->order($code, 'pending', ['payment_receipt_path' => 'private/payment_receipts/old.jpg']);

            $result = app(PaymentReceiptIntake::class)->receive($this->conversation, $this->receipt());

            $this->assertSame('attached', $result['outcome'], "'{$code}'");
            $fresh = $order->fresh();
            $this->assertSame('verification_pending', $fresh->payment_status, "'{$code}'");
            $this->assertNotSame('private/payment_receipts/old.jpg', $fresh->payment_receipt_path, "'{$code}': the new receipt is attached");
            $this->assertSame(BusinessPaymentMethodService::RECEIPT_SUBMITTED, BusinessPaymentMethodService::receiptState($fresh));

            $verified = app(RestaurantOrderActionService::class)->verifyPayment($fresh, $this->owner);
            $this->assertSame('paid', $verified->payment_status, "'{$code}'");
            $this->assertSame(BusinessPaymentMethodService::RECEIPT_VERIFIED, BusinessPaymentMethodService::receiptState($verified));
        }
    }

    public function test_legacy_intake_accepts_historical_codes_in_any_case(): void
    {
        $order = $this->order(' BANK ', 'pending', ['payment_receipt_path' => 'private/payment_receipts/old.jpg']);

        $this->legacyReceive($this->receipt());

        $this->assertSame('verification_pending', $order->fresh()->payment_status);
        $this->assertNotSame('private/payment_receipts/old.jpg', $order->fresh()->payment_receipt_path);
        $this->assertSame('paid', app(RestaurantOrderActionService::class)->verifyPayment($order->fresh(), $this->owner)->payment_status);
    }

    public function test_both_intakes_keep_tenant_and_customer_boundaries(): void
    {
        $otherTenant = $this->tenant('other-historical-tenant');
        $foreign = $this->order(' BANK ', 'pending', [], $otherTenant);
        $otherCustomer = Customer::create(['business_id' => $this->business->id, 'name' => 'Someone Else', 'phone' => '+923009990000']);
        $otherConversation = Conversation::create(['business_id' => $this->business->id, 'customer_id' => $otherCustomer->id, 'channel' => 'whatsapp', 'handling_mode' => 'ai']);
        $neighbour = $this->order('ONLINE', 'pending', [], [$this->business, $otherCustomer, $otherConversation]);

        $kernel = app(PaymentReceiptIntake::class)->receive($this->conversation, $this->receipt());
        $this->assertSame('no_eligible_order', $kernel['outcome']);

        $this->legacyReceive($this->receipt());

        foreach ([$foreign, $neighbour] as $order) {
            $this->assertSame('pending', $order->fresh()->payment_status);
            $this->assertNull($order->fresh()->payment_receipt_path);
        }
    }

    public function test_paid_and_under_review_orders_are_not_asked_for_another_receipt(): void
    {
        foreach (['paid' => BusinessPaymentMethodService::RECEIPT_VERIFIED, 'verification_pending' => BusinessPaymentMethodService::RECEIPT_SUBMITTED] as $status => $state) {
            $order = $this->order(' BANK ', $status, ['payment_receipt_path' => 'private/payment_receipts/kept.jpg']);

            $this->assertSame($state, BusinessPaymentMethodService::receiptState($order));
            $this->assertFalse(BusinessPaymentMethodService::receiptOutstanding($state));
            $this->assertSame(0, BusinessPaymentMethodService::whereReceiptMethod(RestaurantOrder::query())->whereKey($order->id)->whereIn('payment_status', ['awaiting_receipt', 'rejected', 'pending'])->count(), "{$status}: not a receipt candidate");
        }
    }

    public function test_canonical_codes_and_cash_match_as_before(): void
    {
        foreach (['jazzcash', 'easypaisa', 'bank_transfer'] as $code) {
            $this->assertSame(1, BusinessPaymentMethodService::whereReceiptMethod(RestaurantOrder::query())->whereKey($this->order($code, 'awaiting_receipt')->id)->count(), $code);
        }
        foreach (['cod', 'COD', 'cash', 'card'] as $code) {
            $this->assertSame(0, BusinessPaymentMethodService::whereReceiptMethod(RestaurantOrder::query())->whereKey($this->order($code)->id)->count(), $code);
        }
    }
}
