<?php

namespace Tests\Feature;

use App\Domain\CommercialBilling\CommercialOrderBillingService;
use App\Domain\CommercialBilling\CommercialPricingVersionService;
use App\Domain\CommercialBilling\CommercialStatementService;
use App\Models\Business;
use App\Models\Customer;
use App\Models\RestaurantOrder;
use App\Models\RestaurantOrderItem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use ReflectionMethod;
use RuntimeException;
use Tests\TestCase;

class CommercialStatementMembershipMigrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_preflight_accepts_a_healthy_finalized_statement(): void
    {
        [, $statement] = $this->finalizedStatement();

        $items = $this->validatedLegacyItems();

        $this->assertCount(1, $items);
        $this->assertSame($statement->id, $items[0]['business_billing_statement_id']);
    }

    public function test_preflight_rejects_a_billable_order_count_mismatch(): void
    {
        [, $statement] = $this->finalizedStatement();
        DB::table('business_billing_statements')->where('id', $statement->id)->update(['billable_orders' => 2]);

        $this->assertPreflightFails('billable order count');
    }

    public function test_preflight_rejects_a_gross_fee_mismatch(): void
    {
        [, $statement] = $this->finalizedStatement();
        DB::table('business_billing_statements')->where('id', $statement->id)->update(['gross_fee_minor' => 1]);

        $this->assertPreflightFails('gross fee');
    }

    public function test_preflight_rejects_an_eligible_value_mismatch(): void
    {
        [, $statement] = $this->finalizedStatement();
        DB::table('business_billing_statements')->where('id', $statement->id)->update(['eligible_order_value_minor' => 1]);

        $this->assertPreflightFails('eligible order value');
    }

    public function test_preflight_rejects_missing_and_cross_business_entries(): void
    {
        [, $statement] = $this->finalizedStatement();
        DB::table('business_billing_statements')->where('id', $statement->id)->update(['entry_snapshot' => json_encode([(string) Str::uuid()])]);

        $this->assertPreflightFails('missing or cross-business');
    }

    public function test_preflight_rejects_cross_business_entries(): void
    {
        [, $statement] = $this->finalizedStatement();
        [, $otherStatement, $otherEntry] = $this->finalizedStatement();
        DB::table('business_billing_statements')->where('id', $otherStatement->id)->update([
            'entry_snapshot' => json_encode([]),
            'billable_orders' => 0,
            'eligible_order_value_minor' => 0,
            'gross_fee_minor' => 0,
        ]);
        DB::table('business_billing_statements')->where('id', $statement->id)->update(['entry_snapshot' => json_encode([$otherEntry->id])]);

        $this->assertPreflightFails('missing or cross-business');
    }

    public function test_preflight_rejects_currency_mismatches(): void
    {
        [, $statement] = $this->finalizedStatement();
        DB::table('business_billing_statements')->where('id', $statement->id)->update(['currency' => 'USD']);

        $this->assertPreflightFails('currency mismatch');
    }

    private function finalizedStatement(): array
    {
        $business = Business::create([
            'name' => 'Migration Billing '.uniqid(),
            'slug' => 'migration-billing-'.uniqid(),
            'type' => 'restaurant',
            'phone' => '+923001234567',
            'currency' => 'PKR',
            'is_active' => true,
            'approval_status' => 'approved',
        ]);
        app(CommercialPricingVersionService::class)->create($business->id, [
            'billing_model' => 'percentage',
            'rate_basis_points' => 1000,
            'billable_sources' => ['web'],
            'eligible_value_components' => ['items'],
            'discount_treatment' => 'after_discount',
            'charge_trigger' => 'completed',
            'billing_cycle' => 'per_order',
            'currency' => 'PKR',
            'effective_from' => now()->subDay(),
        ]);
        $customer = Customer::create(['business_id' => $business->id, 'name' => 'Migration Customer', 'phone' => '+92300'.random_int(1000000, 9999999)]);
        $order = RestaurantOrder::create([
            'business_id' => $business->id,
            'customer_id' => $customer->id,
            'order_number' => 'MIG-'.uniqid(),
            'status' => 'completed',
            'fulfillment_type' => 'delivery',
            'subtotal' => '100.00',
            'delivery_fee' => '0.00',
            'discount' => '0.00',
            'total' => '100.00',
            'payment_method' => 'cod',
            'payment_status' => 'pending',
            'source' => 'web',
            'is_test' => false,
            'placed_at' => now()->subHour(),
            'completed_at' => now(),
        ]);
        RestaurantOrderItem::create([
            'restaurant_order_id' => $order->id,
            'item_name_snapshot' => 'Migration meal',
            'unit_price' => '100.00',
            'quantity' => 1,
            'variant_price_adjustment' => '0.00',
            'line_total' => '100.00',
        ]);
        $entry = app(CommercialOrderBillingService::class)->process($order->id);
        $statement = app(CommercialStatementService::class)->finalize(
            app(CommercialStatementService::class)->generateDraft($business->id, now()->subDay(), now()->addDay()),
            'superadmin-1',
            'Historical close',
        );

        return [$business, $statement, $entry];
    }

    /** @return array<int, array<string, mixed>> */
    private function validatedLegacyItems(): array
    {
        $migration = require database_path('migrations/2026_10_01_000011_add_commercial_statement_membership_and_due_date.php');
        $method = new ReflectionMethod($migration, 'validatedLegacyFinalizedItems');

        return $method->invoke($migration);
    }

    private function assertPreflightFails(string $message): void
    {
        try {
            $this->validatedLegacyItems();
            $this->fail('Expected the legacy statement preflight to abort.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString($message, $exception->getMessage());
        }
    }
}
