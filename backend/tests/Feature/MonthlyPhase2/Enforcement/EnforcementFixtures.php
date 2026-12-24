<?php

namespace Tests\Feature\MonthlyPhase2\Enforcement;

use App\Models\Business;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Support\TableToken;
use Illuminate\Support\Str;
use Tests\Feature\MonthlyPhase1\MonthlyFixtures;
use Tests\Support\FakePlanEntitlementSource;

/**
 * Cohort builders for the Phase 2 enforcement tests. Three cohorts, always the same restaurant shape:
 *   monthly  a monthly restaurant whose plan carries exactly the given features (FakePlanEntitlementSource)
 *   payg     a prepaid restaurant (never consults a plan)
 *   legacy   a legacy weekly restaurant on the given plan name ('Starter' lacks analytics / flyers / knowledge, 'Business' has all)
 */
trait EnforcementFixtures
{
    use MonthlyFixtures;

    private int $enfSeq = 0;

    /** @param list<string>|null $planFeatures only for monthly */
    protected function restaurant(string $cohort, ?array $planFeatures = [], string $legacyPlan = 'Business', array $meta = []): Business
    {
        $n = ++$this->enfSeq;
        $business = Business::create([
            'name' => "Enforce Kitchen {$n}", 'slug' => 'enforce-kitchen-'.$n.'-'.Str::lower(Str::random(4)), 'type' => 'restaurant', 'phone' => '+923001234567',
            'currency' => 'PKR', 'timezone' => 'UTC', 'plan' => $legacyPlan, 'is_active' => true, 'approval_status' => 'approved',
            'metadata' => array_merge([
                'ai_active' => true, 'delivery_fee' => 0.0, 'accept_orders_when_closed' => true, 'opening_time' => '00:00', 'closing_time' => '00:00',
                'payment_settings' => ['cod_enabled' => true, 'default_payment_method' => 'cod'],
                'delivery_pricing' => ['zones' => [['name' => 'Default Zone', 'fee' => 0, 'min_order' => 0]]],
                'table_ordering' => ['enabled' => true, 'tables' => ['1', '2'], 'require_customer_name' => false, 'require_customer_phone' => false, 'auto_confirm' => true],
            ], $meta),
        ]);
        $business->forceFill(['ai_enabled' => true])->save();

        if ($cohort === 'monthly') {
            $this->addHistory($business, 1, 'monthly_subscription', now()->subDay());
            FakePlanEntitlementSource::bind($planFeatures);
        } elseif ($cohort === 'payg') {
            $this->markPrepaid($business);
        }

        $category = MenuCategory::create(['business_id' => $business->id, 'name' => 'Mains', 'sort_order' => 1, 'is_active' => true]);
        MenuItem::create(['business_id' => $business->id, 'category_id' => $category->id, 'name' => 'House Karahi', 'price' => 1500, 'is_available' => true]);

        return $business->fresh();
    }

    protected function menuItemId(Business $business): string
    {
        return (string) MenuItem::where('business_id', $business->id)->value('id');
    }

    protected function webOrder(Business $business, ?string $key = null)
    {
        return $this->postJson("/api/v1/storefront/{$business->slug}/web-orders", [
            'fulfillment_type' => 'pickup', 'customer_name' => 'Ayesha', 'customer_phone' => '+923001234567', 'payment_method' => 'cod',
            'idempotency_key' => $key ?? 'web-'.Str::random(12),
            'items' => [['menu_item_id' => $this->menuItemId($business), 'quantity' => 1]],
        ]);
    }

    protected function qrOrder(Business $business, string $table = '1', ?string $key = null, array $headers = [])
    {
        return $this->postJson("/api/v1/storefront/{$business->slug}/orders", [
            'table_number' => $table, 'table_token' => TableToken::generate($business->id, $table), 'idempotency_key' => $key ?? 'qr-'.Str::random(12),
            'items' => [['menu_item_id' => $this->menuItemId($business), 'quantity' => 1]],
            'customer_name' => 'Table Guest', 'customer_phone' => '+923007654321',
        ], $headers);
    }
}
