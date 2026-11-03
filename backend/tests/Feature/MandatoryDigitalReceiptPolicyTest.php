<?php

namespace Tests\Feature;

use App\Domain\Agent\Restaurant\CheckoutService;
use App\Domain\Agent\Tools\ToolContext;
use App\Domain\AI\Services\CatalogFactualValidator;
use App\Domain\Restaurant\Services\OrderAuthorizationContext;
use App\Domain\Restaurant\Services\RestaurantOrderActionService;
use App\Domain\Restaurant\Services\RestaurantOrderService;
use App\Models\Business;
use App\Models\BusinessMember;
use App\Models\Conversation;
use App\Models\Customer;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\RestaurantOrder;
use App\Models\User;
use App\Services\BusinessPaymentMethodService;
use App\Services\BusinessProfileService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use Tests\TestCase;

/**
 * JazzCash, EasyPaisa and bank transfer always need a payment receipt; cash never does.
 * The old payment_settings.receipt_required toggle, still stored by some businesses, changes nothing.
 */
class MandatoryDigitalReceiptPolicyTest extends TestCase
{
    use RefreshDatabase;

    private const EXPECTED = ['cod' => false, 'jazzcash' => true, 'easypaisa' => true, 'bank_transfer' => true];

    private Business $business;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        $this->business = Business::create([
            'name' => 'Receipt Policy Restaurant',
            'slug' => 'receipt-policy-restaurant',
            'type' => 'restaurant',
            'metadata' => [
                'accept_orders_when_closed' => true,
                'payment_settings' => [
                    'cod_enabled' => true,
                    'receipt_required' => false,
                    'jazzcash' => ['enabled' => true, 'account_title' => 'Policy', 'account_number' => '03001110000'],
                    'easypaisa' => ['enabled' => true, 'account_title' => 'Policy', 'account_number' => '03002220000'],
                    'bank_transfer' => ['enabled' => true, 'bank_name' => 'Meezan Bank', 'account_title' => 'Policy', 'account_number' => '1234567890'],
                ],
            ],
        ]);
        $this->owner = User::factory()->create();
        BusinessMember::create(['business_id' => $this->business->id, 'user_id' => $this->owner->id, 'role' => 'owner', 'is_active' => true]);
    }

    private function dashboardOrder(string $method)
    {
        $category = MenuCategory::firstOrCreate(['business_id' => $this->business->id, 'name' => 'Mains']);
        $item = MenuItem::firstOrCreate(['business_id' => $this->business->id, 'category_id' => $category->id, 'name' => 'Biryani'], ['price' => 450, 'is_available' => true]);
        $customer = Customer::firstOrCreate(['business_id' => $this->business->id, 'phone' => '+923001234500'], ['name' => 'Policy Customer']);

        return app(RestaurantOrderService::class)->createManualOrder($this->business->id, [
            'customer_id' => $customer->id,
            'fulfillment_type' => 'pickup',
            'payment_method' => $method,
            'items' => [['menu_item_id' => $item->id, 'name' => $item->name, 'price' => 450, 'quantity' => 1]],
        ], OrderAuthorizationContext::forUser($this->owner, $this->business));
    }

    public function test_the_canonical_rule_ignores_a_stale_receipt_setting(): void
    {
        $payments = app(BusinessPaymentMethodService::class);

        foreach (self::EXPECTED as $code => $required) {
            $this->assertSame($required, BusinessPaymentMethodService::requiresReceipt($code), $code);
            $this->assertSame($required, $payments->validateForOrder($this->business, $code)['requires_receipt'], $code);
            $this->assertSame($required, collect($payments->getEnabledMethods($this->business))->firstWhere('code', $code)['requires_receipt'], $code);
        }
        $this->assertFalse(BusinessPaymentMethodService::requiresReceipt(null));

        // The configured default goes through the same rule.
        $settings = $this->business->metadata['payment_settings'];
        $this->business->forceFill(['metadata' => array_merge($this->business->metadata, ['payment_settings' => $settings + ['default_payment_method' => 'easypaisa']])])->save();
        $this->assertTrue($payments->validateForOrder($this->business->fresh(), null)['requires_receipt']);
    }

    public function test_dashboard_digital_orders_always_await_a_receipt_and_cash_does_not(): void
    {
        foreach (self::EXPECTED as $code => $required) {
            $this->assertSame($required ? 'awaiting_receipt' : 'pending', $this->dashboardOrder($code)->payment_status, $code);
        }
    }

    public function test_the_business_profile_reports_receipts_from_the_enabled_methods_not_the_old_setting(): void
    {
        $this->assertTrue(app(BusinessProfileService::class)->getAuthoritativeBusinessInfo($this->business)['receipt_required']);

        $this->business->forceFill(['metadata' => array_merge($this->business->metadata, ['payment_settings' => ['cod_enabled' => true, 'receipt_required' => true]])])->save();
        $this->assertFalse(app(BusinessProfileService::class)->getAuthoritativeBusinessInfo($this->business->fresh())['receipt_required'], 'Cash only: nothing needs a receipt.');
    }

    public function test_a_digital_payment_cannot_be_verified_without_receipt_evidence(): void
    {
        $awaiting = $this->dashboardOrder('jazzcash');
        // Created as 'pending' while the old toggle was off: it is not rewritten, and still needs a receipt.
        $historical = $this->dashboardOrder('bank_transfer');
        $historical->forceFill(['payment_status' => 'pending'])->save();

        foreach ([$awaiting, $historical] as $order) {
            $before = $order->fresh()->payment_status;
            try {
                app(RestaurantOrderActionService::class)->verifyPayment($order, $this->owner);
                $this->fail("{$order->payment_method} was verified without a receipt.");
            } catch (InvalidArgumentException $e) {
                $this->assertMatchesRegularExpression('/^(RECEIPT_REQUIRED|PAYMENT_VERIFICATION_NOT_ALLOWED):/', $e->getMessage());
            }
            $this->assertSame($before, $order->fresh()->payment_status);
            $this->assertNull($order->fresh()->payment_verified_at);
        }
    }

    // ---- Stored orders: historical method codes and the receipt's actual state

    /** An order as it already exists in the database (no creation-time validation), e.g. from before this policy. */
    private function storedOrder(string $method, string $paymentStatus, array $extra = []): RestaurantOrder
    {
        $customer = Customer::firstOrCreate(['business_id' => $this->business->id, 'phone' => '+923001234500'], ['name' => 'Policy Customer']);
        $conversation = Conversation::firstOrCreate(['business_id' => $this->business->id, 'customer_id' => $customer->id], ['channel' => 'test', 'handling_mode' => 'ai']);

        return RestaurantOrder::create(array_merge([
            'business_id' => $this->business->id,
            'customer_id' => $customer->id,
            'conversation_id' => $conversation->id,
            'order_number' => 'OP-HIST-'.(RestaurantOrder::count() + 1),
            'status' => 'new',
            'fulfillment_type' => 'pickup',
            'subtotal' => 450, 'delivery_fee' => 0, 'discount' => 0, 'total' => 450,
            'payment_method' => $method,
            'payment_status' => $paymentStatus,
            'placed_at' => now(),
        ], $extra));
    }

    private function legacyResult(RestaurantOrder $order): array
    {
        return app(RestaurantOrderService::class)->formatForAi($order->fresh(), true);
    }

    private function kernelFacts(RestaurantOrder $order): array
    {
        $facts = new \ReflectionMethod(CheckoutService::class, 'orderFacts');

        return $facts->invoke(app(CheckoutService::class), $order->fresh(), new ToolContext($this->business, $order->conversation, null));
    }

    public function test_historical_digital_codes_still_need_receipts_and_are_never_described_as_cash(): void
    {
        foreach (['bank', 'online', 'manual_online', ' BANK '] as $code) {
            $this->assertTrue(BusinessPaymentMethodService::requiresReceipt($code), $code);
            $this->assertFalse(BusinessPaymentMethodService::isCash($code), $code);
        }
        $this->assertEqualsCanonicalizing(['jazzcash', 'easypaisa', 'bank_transfer', 'online', 'bank', 'manual_online'], BusinessPaymentMethodService::receiptMethods());

        foreach (['bank', 'online', 'manual_online'] as $code) {
            $result = $this->legacyResult($this->storedOrder($code, 'pending'));

            $this->assertTrue($result['requires_receipt'], $code);
            $this->assertSame(BusinessPaymentMethodService::RECEIPT_REQUIRED, $result['receipt_status'], $code);
            $this->assertStringContainsString('receipt/screenshot bhej dein', $result['instructions'], $code);
            $this->assertStringNotContainsString('Cash on Delivery', $result['instructions'], $code);
        }

        // New orders still only take the canonical codes.
        $this->assertSame('bank_transfer', app(BusinessPaymentMethodService::class)->validateForOrder($this->business, 'bank')['method']);
        foreach (['online', 'manual_online'] as $code) {
            try {
                app(BusinessPaymentMethodService::class)->validateForOrder($this->business, $code);
                $this->fail("{$code} was accepted for a new order.");
            } catch (InvalidArgumentException $e) {
                $this->assertStringStartsWith('INVALID_PAYMENT_METHOD', $e->getMessage());
            }
        }
    }

    public function test_an_unknown_stored_method_is_not_treated_as_cash(): void
    {
        $result = $this->legacyResult($this->storedOrder('card', 'pending'));

        $this->assertFalse($result['requires_receipt']);
        $this->assertSame(BusinessPaymentMethodService::RECEIPT_NOT_APPLICABLE, $result['receipt_status']);
        $this->assertStringNotContainsString('Cash on Delivery', $result['instructions']);
        $this->assertStringContainsString('Do NOT ask for a payment receipt', $result['instructions']);
    }

    public function test_replayed_digital_orders_follow_the_receipts_actual_state(): void
    {
        $cases = [
            'paid' => ['paid', [], BusinessPaymentMethodService::RECEIPT_VERIFIED, 'payment has already been verified'],
            'under review' => ['verification_pending', ['payment_receipt_path' => 'private/payment_receipts/r1.jpg'], BusinessPaymentMethodService::RECEIPT_SUBMITTED, 'already been received'],
            'historical pending with an old file (only verification_pending is verifiable)' => ['pending', ['payment_receipt_path' => 'private/payment_receipts/r2.jpg'], BusinessPaymentMethodService::RECEIPT_REQUIRED, 'receipt/screenshot bhej dein'],
            'historical pending without a receipt' => ['pending', [], BusinessPaymentMethodService::RECEIPT_REQUIRED, 'receipt/screenshot bhej dein'],
            'awaiting' => ['awaiting_receipt', [], BusinessPaymentMethodService::RECEIPT_REQUIRED, 'receipt/screenshot bhej dein'],
            'rejected' => ['rejected', [], BusinessPaymentMethodService::RECEIPT_RESUBMIT, 'clear replacement receipt/screenshot'],
            'cancelled' => ['awaiting_receipt', ['status' => 'cancelled'], BusinessPaymentMethodService::RECEIPT_ORDER_CLOSED, 'is cancelled'],
            'completed and paid' => ['paid', ['status' => 'completed'], BusinessPaymentMethodService::RECEIPT_VERIFIED, 'payment has already been verified'],
        ];

        foreach ($cases as $label => [$paymentStatus, $extra, $state, $phrase]) {
            $order = $this->storedOrder('jazzcash', $paymentStatus, $extra);
            $legacy = $this->legacyResult($order);
            $kernel = $this->kernelFacts($order);
            $outstanding = BusinessPaymentMethodService::receiptOutstanding($state);

            $this->assertTrue($legacy['requires_receipt'], "{$label}: the method always needs a receipt");
            $this->assertSame($state, $legacy['receipt_status'], $label);
            $this->assertStringContainsString($phrase, $legacy['instructions'], $label);
            if (! $outstanding) {
                $this->assertStringNotContainsString('bhej dein', $legacy['instructions'], "{$label}: no new receipt is requested");
                $this->assertStringNotContainsString('pending state', $legacy['instructions'], $label);
            }

            $this->assertTrue($kernel['receipt_required'], $label);
            $this->assertSame($state, $kernel['receipt_status'], $label);
            $this->assertSame($outstanding, array_key_exists('payment_instructions', $kernel), "{$label}: account details only while payment evidence is outstanding");
            $this->assertSame($paymentStatus, $order->fresh()->payment_status, "{$label}: the stored order is not changed");
        }
    }

    public function test_cash_orders_are_unchanged(): void
    {
        $order = $this->storedOrder('cod', 'pending');
        $legacy = $this->legacyResult($order);
        $kernel = $this->kernelFacts($order);

        $this->assertFalse($legacy['requires_receipt']);
        $this->assertSame(BusinessPaymentMethodService::RECEIPT_NOT_APPLICABLE, $legacy['receipt_status']);
        $this->assertSame("Order {$order->order_number} has been placed with Cash on Delivery. Total bill is {$order->total} PKR. State that order has been received.", $legacy['instructions']);
        $this->assertFalse($kernel['receipt_required']);
        $this->assertSame(BusinessPaymentMethodService::RECEIPT_NOT_APPLICABLE, $kernel['receipt_status']);
        $this->assertArrayNotHasKey('payment_instructions', $kernel);
    }

    public function test_the_reply_validator_never_demands_a_receipt_for_an_already_paid_replay(): void
    {
        $validator = new CatalogFactualValidator;
        $check = function (RestaurantOrder $order, string $reply) use ($validator) {
            return $validator->validate($reply, 'order confirm', [
                'business_id' => (string) $this->business->id,
                'conversation_id' => (string) $order->conversation_id,
                'target_language' => 'romanUrdu',
            ], [['tool' => 'Create_Order', 'result' => ['success' => true] + $this->legacyResult($order)]]);
        };

        $paid = $this->storedOrder('jazzcash', 'paid');
        $result = $check($paid, "Aap ka order #{$paid->order_number} pehle se place hai aur payment verify ho chuki hai.");
        $this->assertNotContains('payment_receipt_verification_required', $result['violations'] ?? []);
        $this->assertStringNotContainsString('receipt/screenshot share', $result['reply']);

        $submitted = $this->storedOrder('bank_transfer', 'verification_pending', ['payment_receipt_path' => 'private/payment_receipts/r3.jpg']);
        $result = $check($submitted, "Order #{$submitted->order_number} ki receipt mil gayi hai, verification jari hai.");
        $this->assertNotContains('payment_receipt_verification_required', $result['violations'] ?? []);

        // An outstanding receipt is still enforced.
        $awaiting = $this->storedOrder('easypaisa', 'awaiting_receipt');
        $result = $check($awaiting, "Order #{$awaiting->order_number} place ho gaya, payment verify ho gayi hai.");
        $this->assertContains('payment_receipt_verification_required', $result['violations']);
    }
}
