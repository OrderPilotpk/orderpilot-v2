<?php

namespace Tests\Feature;

use App\Domain\CommercialBilling\CommercialOrderBillingService;
use App\Domain\CommercialBilling\CommercialPricingVersionService;
use App\Domain\CommercialBilling\CommercialStatementService;
use App\Models\Business;
use App\Models\Customer;
use App\Models\RestaurantOrder;
use App\Models\RestaurantOrderItem;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use ReflectionMethod;
use RuntimeException;
use Tests\TestCase;

class CommercialStatementMembershipMigrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_actual_migration_up_backfills_legacy_membership_due_date_and_preserves_financial_totals(): void
    {
        config()->set('commercial_billing.payment_terms_days', 5);
        [, $statement, $entry] = $this->finalizedStatement();
        $before = $statement->only([
            'billable_orders', 'eligible_order_value_minor', 'gross_fee_minor', 'final_payable_minor', 'entry_snapshot',
        ]);

        $migration = $this->statementMembershipMigration();
        $migration->down();
        $this->assertFalse(Schema::hasColumn('business_billing_statements', 'due_at'));
        $this->assertFalse(Schema::hasTable('business_billing_statement_items'));

        $migration->up();

        $this->assertTrue(Schema::hasColumn('business_billing_statements', 'due_at'));
        $this->assertTrue(Schema::hasTable('business_billing_statement_items'));
        $item = DB::table('business_billing_statement_items')->sole();
        $this->assertSame($statement->id, $item->business_billing_statement_id);
        $this->assertSame($entry->id, $item->order_billing_entry_id);
        $this->assertSame($entry->eligible_value_minor, $item->eligible_value_minor);
        $this->assertSame($entry->fee_amount_minor, $item->fee_amount_minor);
        $this->assertSame($entry->currency, $item->currency);

        $after = DB::table('business_billing_statements')->where('id', $statement->id)->first();
        $this->assertSame($statement->period_end->copy()->addDays(5)->format('Y-m-d H:i:s'), Carbon::parse($after->due_at)->format('Y-m-d H:i:s'));
        $this->assertSame($before['billable_orders'], (int) $after->billable_orders);
        $this->assertSame($before['eligible_order_value_minor'], (int) $after->eligible_order_value_minor);
        $this->assertSame($before['gross_fee_minor'], (int) $after->gross_fee_minor);
        $this->assertSame($before['final_payable_minor'], (int) $after->final_payable_minor);
        $this->assertSame($before['entry_snapshot'], json_decode($after->entry_snapshot, true));
    }

    public function test_actual_migration_up_aborts_before_ddl_or_historical_total_rewrites_for_invalid_legacy_statement(): void
    {
        [, $statement] = $this->finalizedStatement();
        $migration = $this->statementMembershipMigration();
        $migration->down();
        DB::table('business_billing_statements')->where('id', $statement->id)->update(['gross_fee_minor' => 1]);

        try {
            $migration->up();
            $this->fail('Expected the real migration path to abort.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('gross fee', $exception->getMessage());
        }

        $this->assertFalse(Schema::hasColumn('business_billing_statements', 'due_at'));
        $this->assertFalse(Schema::hasTable('business_billing_statement_items'));
        $this->assertSame(1, (int) DB::table('business_billing_statements')->where('id', $statement->id)->value('gross_fee_minor'));

        DB::table('business_billing_statements')->where('id', $statement->id)->update(['gross_fee_minor' => $statement->gross_fee_minor]);
        $migration->up();
    }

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
        $this->provisionPayPerOrderContract($business, now()->subYears(2));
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
            'placed_at' => now()->subHours(2),
            'completed_at' => now()->subHour(),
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
            app(CommercialStatementService::class)->generateDraft($business->id, now()->subDay(), now()->subMinute()),
            'superadmin-1',
            'Historical close',
        );

        return [$business, $statement, $entry];
    }

    /** @return array<int, array<string, mixed>> */
    private function validatedLegacyItems(): array
    {
        $migration = $this->statementMembershipMigration();
        $method = new ReflectionMethod($migration, 'validatedLegacyFinalizedItems');

        return $method->invoke($migration);
    }

    private function statementMembershipMigration(): object
    {
        return require database_path('migrations/2026_10_01_000011_add_commercial_statement_membership_and_due_date.php');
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
