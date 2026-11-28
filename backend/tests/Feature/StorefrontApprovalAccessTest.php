<?php

namespace Tests\Feature;

use App\Domain\CommercialBilling\BillingModeService;
use App\Domain\CommercialBilling\Wallet\WalletService;
use App\Models\Business;
use App\Models\BusinessStorefrontDomain;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\RestaurantOrder;
use App\Models\WalletReservation;
use App\Services\StorefrontTenantResolver;
use App\Support\TableToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * A restaurant that is pending approval or rejected has no public storefront, even when its record is active: menu,
 * host resolution, QR and web ordering all answer "not found", on its slug, subdomain and custom domain. Approved and
 * legacy (NULL approval) restaurants are unchanged, including expired-trial prepaid Web/QR ordering on an empty wallet.
 */
class StorefrontApprovalAccessTest extends TestCase
{
    use RefreshDatabase;

    private int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();
        config(['commercial_billing.prepaid_enabled' => true, 'storefront.base_domain' => 'orderpilot.pk']);
    }

    public function test_pending_and_rejected_active_restaurants_have_no_menu_on_slug_subdomain_or_custom_domain(): void
    {
        foreach (['pending', 'rejected'] as $approval) {
            $business = $this->restaurant($approval);
            $host = 'order.'.$business->slug.'.example.com';
            $this->customDomain($business, $host);

            $this->assertNotFound($this->getJson('/api/v1/storefront/'.$business->slug.'/menu'), "{$approval} slug menu");
            $this->assertNotFound($this->getJson('/api/v1/storefront/'.$business->slug.'/menu', ['X-Storefront-Host' => $business->slug.'.orderpilot.pk']), "{$approval} subdomain menu");
            $this->assertNotFound($this->getJson('/api/v1/storefront/'.$business->slug.'/menu', ['X-Storefront-Host' => $host]), "{$approval} custom domain menu");
            $this->assertNotFound($this->getJson('/api/v1/storefront/resolve', ['X-Storefront-Host' => $business->slug.'.orderpilot.pk']), "{$approval} subdomain resolve");
            $this->assertNotFound($this->getJson('/api/v1/storefront/resolve', ['X-Storefront-Host' => $host]), "{$approval} custom domain resolve");
        }
    }

    public function test_pending_and_rejected_active_restaurants_cannot_take_web_or_qr_orders(): void
    {
        foreach (['pending', 'rejected'] as $approval) {
            $business = $this->restaurant($approval);

            $this->assertNotSame(201, $this->placeWebOrder($business)->status(), "{$approval} web order");
            $this->assertNotSame(201, $this->placeQrOrder($business)->status(), "{$approval} QR order");
            $this->assertNotSame(200, $this->getJson('/api/v1/storefront/'.$business->slug.'/table/validate?table_number=1&table_token='.urlencode(TableToken::generate($business->id, '1')))->status(), "{$approval} table validate");
            $this->assertSame(0, RestaurantOrder::withoutGlobalScopes()->where('business_id', $business->id)->count(), "{$approval} no order");
        }
    }

    public function test_approved_and_legacy_null_approval_restaurants_keep_their_storefront_everywhere(): void
    {
        $approved = $this->restaurant('approved');
        $approvedHost = 'order.'.$approved->slug.'.example.com';
        $this->customDomain($approved, $approvedHost);

        $this->getJson('/api/v1/storefront/'.$approved->slug.'/menu')->assertOk()->assertJsonPath('data.restaurant.slug', $approved->slug);
        $this->getJson('/api/v1/storefront/'.$approved->slug.'/menu', ['X-Storefront-Host' => $approved->slug.'.orderpilot.pk'])->assertOk();
        $this->getJson('/api/v1/storefront/'.$approved->slug.'/menu', ['X-Storefront-Host' => $approvedHost])->assertOk();
        $this->getJson('/api/v1/storefront/resolve', ['X-Storefront-Host' => $approvedHost])->assertOk()->assertJsonPath('data.slug', $approved->slug);
        $this->placeWebOrder($approved)->assertCreated();
        $this->placeQrOrder($approved)->assertCreated();

        // The column is NOT NULL today, so a NULL approval cannot be stored; the rule still treats one as a legacy
        // approved account (the `?? 'approved'` convention used elsewhere), and only pending/rejected are refused.
        $check = new \ReflectionMethod(StorefrontTenantResolver::class, 'isApprovedForPublicStorefront');
        $resolver = app(StorefrontTenantResolver::class);
        $with = fn (?string $status) => (new Business)->forceFill(['approval_status' => $status]);
        $this->assertTrue($check->invoke($resolver, $with(null)));
        $this->assertTrue($check->invoke($resolver, $with('approved')));
        $this->assertFalse($check->invoke($resolver, $with('pending')));
        $this->assertFalse($check->invoke($resolver, $with('rejected')));
    }

    public function test_an_approved_expired_prepaid_restaurant_with_an_empty_wallet_keeps_web_and_qr_ordering(): void
    {
        $business = $this->restaurant('approved', expiredPrepaid: true);
        $this->assertTrue($business->isTrialExpired());
        $this->assertSame(0, app(WalletService::class)->summary($business->id)['available_minor']);

        $this->getJson('/api/v1/storefront/'.$business->slug.'/menu')->assertOk();
        $this->placeWebOrder($business)->assertCreated();
        $this->placeQrOrder($business)->assertCreated();
        $this->assertSame(2, RestaurantOrder::withoutGlobalScopes()->where('business_id', $business->id)->count());
        $this->assertSame(0, WalletReservation::withoutGlobalScopes()->where('business_id', $business->id)->count());

        // The same restaurant before approval (or rejected) has no storefront at all.
        DB::table('businesses')->where('id', $business->id)->update(['approval_status' => 'rejected']);
        $this->assertNotFound($this->getJson('/api/v1/storefront/'.$business->slug.'/menu'), 'rejected prepaid menu');
        $this->assertNotSame(201, $this->placeWebOrder($business, 'again')->status());
    }

    public function test_an_inactive_restaurant_is_still_not_found(): void
    {
        $business = $this->restaurant('approved', active: false);
        $this->assertNotFound($this->getJson('/api/v1/storefront/'.$business->slug.'/menu'), 'inactive menu');
    }

    // ---- helpers ------------------------------------------------------------------------------------------------------

    private function assertNotFound($response, string $label): void
    {
        $this->assertSame(404, $response->status(), $label.': '.$response->getContent());
        $this->assertSame('NOT_FOUND', $response->json('error.code'), $label);
    }

    private function restaurant(string $approval, bool $expiredPrepaid = false, bool $active = true): Business
    {
        $business = Business::create([
            'name' => 'Storefront '.++$this->seq, 'slug' => 'storefront-'.$this->seq.'-'.Str::lower(Str::random(5)), 'type' => 'restaurant',
            'phone' => '+923001234567', 'currency' => 'PKR', 'plan' => 'Business', 'is_active' => $active, 'approval_status' => $approval,
            'metadata' => [
                'opening_time' => '00:00', 'closing_time' => '00:00', 'accept_orders_when_closed' => true,
                'payment_settings' => ['cod_enabled' => true, 'default_payment_method' => 'cod'],
                'table_ordering' => ['enabled' => true, 'auto_confirm' => true, 'tables' => ['1', '2', '3']],
            ],
        ]);
        if ($expiredPrepaid) {
            $business->forceFill(['trial_ends_at' => now()->subDays(3)])->save();
            app(BillingModeService::class)->assignToNewBusiness($business);
            $this->assertTrue(app(BillingModeService::class)->isPrepaid($business->id));
        }
        $category = MenuCategory::create(['business_id' => $business->id, 'name' => 'Meals', 'sort_order' => 1, 'is_active' => true]);
        MenuItem::create(['business_id' => $business->id, 'category_id' => $category->id, 'name' => 'Platter', 'price' => 1500, 'is_available' => true]);

        return $business->fresh();
    }

    private function customDomain(Business $business, string $host): void
    {
        BusinessStorefrontDomain::create([
            'business_id' => $business->id, 'hostname' => $host, 'status' => 'active', 'is_active' => true, 'is_verified' => true, 'is_primary' => true,
        ]);
    }

    private function itemId(Business $business): string
    {
        return (string) MenuItem::withoutGlobalScopes()->where('business_id', $business->id)->value('id');
    }

    private function placeWebOrder(Business $business, string $key = 'web')
    {
        return $this->postJson('/api/v1/storefront/'.$business->slug.'/web-orders', [
            'fulfillment_type' => 'pickup', 'customer_name' => 'Ayesha', 'customer_phone' => '+923001234567', 'payment_method' => 'cod',
            'idempotency_key' => $key.'-'.$business->id,
            'items' => [['menu_item_id' => $this->itemId($business), 'quantity' => 1, 'expected_unit_price' => 1500]],
        ]);
    }

    private function placeQrOrder(Business $business)
    {
        return $this->postJson('/api/v1/storefront/'.$business->slug.'/orders', [
            'table_number' => '1', 'table_token' => TableToken::generate($business->id, '1'),
            'customer_name' => 'Guest Dine In', 'customer_phone' => '+923001234567', 'payment_method' => 'cod',
            'items' => [['menu_item_id' => $this->itemId($business), 'quantity' => 1]],
        ]);
    }
}
