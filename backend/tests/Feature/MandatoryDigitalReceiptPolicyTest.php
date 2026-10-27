<?php

namespace Tests\Feature;

use App\Domain\Restaurant\Services\OrderAuthorizationContext;
use App\Domain\Restaurant\Services\RestaurantOrderActionService;
use App\Domain\Restaurant\Services\RestaurantOrderService;
use App\Models\Business;
use App\Models\BusinessMember;
use App\Models\Customer;
use App\Models\MenuCategory;
use App\Models\MenuItem;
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
}
