<?php

namespace Tests\Feature\MonthlyPhase1;

use App\Models\Business;
use App\Models\OrderBillingEntry;
use App\Models\BusinessBillingStatementItem;
use App\Models\BusinessBillingStatement;
use App\Models\BusinessBillingMode;
use App\Models\BusinessCommercialModel;
use App\Models\Customer;
use App\Models\RestaurantOrder;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\Schema;

/** Small builders shared by the Phase 1 (commercial model foundation) tests. No application behaviour lives here. */
trait MonthlyFixtures
{
    private int $fixtureSeq = 0;

    protected function makeBusiness(): Business
    {
        return Business::create([
            'name' => 'Monthly '.uniqid(), 'slug' => 'monthly-'.uniqid(), 'type' => 'restaurant', 'phone' => '+923001234567',
            'currency' => 'PKR', 'timezone' => 'UTC', 'is_active' => true, 'approval_status' => 'approved',
        ]);
    }

    protected function markPrepaid(Business $business, ?CarbonInterface $effectiveFrom = null): BusinessBillingMode
    {
        return BusinessBillingMode::query()->create([
            'business_id' => $business->id, 'mode' => BusinessBillingMode::MODE_PREPAID, 'source' => BusinessBillingMode::SOURCE_SWITCHED,
            'effective_from' => $effectiveFrom ?? now()->subDays(30), 'reason' => 'test',
        ]);
    }

    protected function addHistory(Business $business, int $sequence, string $model, CarbonInterface $effectiveFrom): BusinessCommercialModel
    {
        return BusinessCommercialModel::query()->create([
            'business_id' => $business->id, 'sequence' => $sequence, 'model' => $model, 'effective_from' => $effectiveFrom, 'source' => 'test',
        ]);
    }

    /** Writes a history row WITHOUT the model's validation, to simulate corrupt data. */
    protected function addCorruptHistory(Business $business, int $sequence, string $model, CarbonInterface $effectiveFrom): void
    {
        DB::table('business_commercial_models')->insert([
            'id' => (string) \Illuminate\Support\Str::uuid(), 'business_id' => $business->id, 'sequence' => $sequence, 'model' => $model,
            'effective_from' => $effectiveFrom, 'source' => 'test', 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /** @param array<string, mixed> $attributes */
    protected function makeOrder(Business $business, array $attributes = []): RestaurantOrder
    {
        $customer = Customer::create(['business_id' => $business->id, 'name' => 'Fixture', 'phone' => '+92300'.random_int(1000000, 9999999)]);

        return RestaurantOrder::create(array_merge([
            'business_id' => $business->id, 'order_number' => 'FX-'.uniqid().(++$this->fixtureSeq), 'customer_id' => $customer->id, 'status' => 'new',
            'fulfillment_type' => 'delivery', 'subtotal' => '1000.00', 'delivery_fee' => '0.00', 'discount' => '0.00', 'total' => '1000.00',
            'payment_method' => 'cod', 'payment_status' => 'pending', 'source' => 'whatsapp_ai', 'is_test' => false, 'placed_at' => now(),
        ], $attributes));
    }

    /**
     * An order exactly as it existed BEFORE Phase 1: no pin, written straight to the table (the pin is immutable once the model has
     * set it, and the model's own safety net would pin it, so a raw insert is the only honest way to build a legacy row).
     *
     * @param array<string, mixed> $attributes
     */
    protected function makeUnpinnedOrder(Business $business, array $attributes = [], ?CarbonInterface $createdAt = null): RestaurantOrder
    {
        $customer = Customer::create(['business_id' => $business->id, 'name' => 'Legacy', 'phone' => '+92300'.random_int(1000000, 9999999)]);
        $id = (string) \Illuminate\Support\Str::uuid();
        $created = $createdAt ?? now();
        DB::table('restaurant_orders')->insert(array_merge([
            'id' => $id, 'business_id' => $business->id, 'order_number' => 'LG-'.uniqid().(++$this->fixtureSeq), 'customer_id' => $customer->id, 'status' => 'completed',
            'fulfillment_type' => 'delivery', 'subtotal' => '1000.00', 'delivery_fee' => '0.00', 'discount' => '0.00', 'total' => '1000.00',
            'payment_method' => 'cod', 'payment_status' => 'pending', 'source' => 'whatsapp_ai', 'is_test' => false, 'placed_at' => $created,
            'commercial_model' => null, 'created_at' => $created, 'updated_at' => $created,
        ], $attributes));

        return RestaurantOrder::withoutGlobalScopes()->findOrFail($id);
    }

    private int $statementSeq = 0;

    protected function reservation(Business $b, RestaurantOrder $order): void
    {
        Schema::disableForeignKeyConstraints();
        DB::table('wallet_reservations')->insert([
            'id' => (string) Str::uuid(), 'business_id' => $b->id, 'wallet_id' => (string) Str::uuid(), 'source_type' => 'restaurant_order', 'source_id' => (string) $order->id,
            'amount_minor' => 100, 'status' => 'released', 'reserved_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    protected function walletTransaction(Business $b, RestaurantOrder $order): void
    {
        $columns = Schema::getColumnListing('wallet_transactions');
        $row = ['id' => (string) Str::uuid(), 'business_id' => $b->id, 'wallet_id' => (string) Str::uuid(), 'type' => 'debit', 'source_type' => 'restaurant_order', 'source_id' => (string) $order->id,
            'amount_minor' => 100, 'balance_delta_minor' => -100, 'reserved_delta_minor' => 0, 'balance_after_minor' => 0, 'reserved_after_minor' => 0, 'currency' => 'PKR', 'revision' => 0, 'idempotency_key' => 'fx-'.uniqid(),
            'created_at' => now(), 'updated_at' => now()];
        Schema::disableForeignKeyConstraints();
        DB::table('wallet_transactions')->insert(array_intersect_key($row, array_flip($columns)) + array_fill_keys(array_diff($columns, array_keys($row), ['id']), null));
    }

    protected function entry(Business $b, RestaurantOrder $order, string $status, ?string $reason): OrderBillingEntry
    {
        return OrderBillingEntry::query()->create([
            'business_id' => $b->id, 'restaurant_order_id' => $order->id, 'order_number_snapshot' => $order->order_number, 'source_snapshot' => 'whatsapp_ai',
            'order_value_minor' => 100000, 'eligible_value_minor' => 100000, 'fee_amount_minor' => 0, 'currency' => 'PKR', 'billing_status' => $status, 'exclusion_reason' => $reason,
        ]);
    }

    protected function statementItem(Business $b, RestaurantOrder $order, OrderBillingEntry $entry): void
    {
        $statement = BusinessBillingStatement::create([
            'business_id' => $b->id, 'statement_number' => 'STMT-'.uniqid(), 'period_start' => now()->subWeeks(++$this->statementSeq)->startOfWeek(), 'period_end' => now()->subWeeks($this->statementSeq)->endOfWeek(),
            'gross_fee_minor' => 5000, 'adjustments_minor' => 0, 'final_payable_minor' => 5000, 'settled_minor' => 0, 'outstanding_minor' => 5000, 'currency' => 'PKR',
            'statement_status' => BusinessBillingStatement::STATUS_FINALIZED, 'collection_status' => 'unpaid', 'finalized_at' => now(), 'due_at' => now()->addDays(7),
        ]);
        BusinessBillingStatementItem::create([
            'business_billing_statement_id' => $statement->id, 'order_billing_entry_id' => $entry->id, 'restaurant_order_id' => $order->id, 'business_id' => $b->id,
            'order_number_snapshot' => $order->order_number, 'eligible_value_minor' => 100000, 'fee_amount_minor' => 5000, 'currency' => 'PKR',
        ]);
    }
}
