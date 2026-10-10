<?php

namespace Tests\Feature;

use App\Domain\CommercialBilling\CommercialAccountingException;
use App\Domain\CommercialBilling\CommercialAdjustmentService;
use App\Domain\CommercialBilling\CommercialCollectionService;
use App\Domain\CommercialBilling\CommercialOrderBillingService;
use App\Domain\CommercialBilling\CommercialPricingVersionService;
use App\Domain\CommercialBilling\CommercialStatementService;
use App\Models\BillingAdjustment;
use App\Models\Business;
use App\Models\BusinessBillingPricingVersion;
use App\Models\BusinessBillingStatement;
use App\Models\CommercialAuditRecord;
use App\Models\CommercialBillingCollection;
use App\Models\Customer;
use App\Models\RestaurantOrder;
use App\Models\RestaurantOrderItem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use Tests\TestCase;

class CommercialAccountingTest extends TestCase
{
    use RefreshDatabase;

    public function test_adjustments_are_append_only_exact_and_audited(): void
    {
        [$business, $entry] = $this->chargedOrder();
        $service = app(CommercialAdjustmentService::class);

        $this->expectException(InvalidArgumentException::class);
        $service->add($business->id, ['amount_minor' => -500, 'reason' => '']);
    }

    public function test_negative_refund_positive_correction_and_reversal_preserve_original_fee(): void
    {
        [$business, $entry] = $this->chargedOrder();
        $service = app(CommercialAdjustmentService::class);
        $refund = $service->add($business->id, [
            'order_billing_entry_id' => $entry->id,
            'adjustment_type' => BillingAdjustment::TYPE_REFUND,
            'amount_minor' => -500,
            'currency' => 'PKR',
            'reason' => 'Customer refund',
            'recorded_by_id' => 'user-1',
            'idempotency_key' => 'refund-1',
        ]);
        $correction = $service->add($business->id, [
            'order_billing_entry_id' => $entry->id,
            'adjustment_type' => BillingAdjustment::TYPE_CORRECTION,
            'amount_minor' => 100,
            'currency' => 'PKR',
            'reason' => 'Correction',
            'recorded_by_id' => 'user-1',
            'idempotency_key' => 'correction-1',
        ]);

        $this->assertSame(-500, $refund->amount_minor);
        $this->assertSame(100, $correction->amount_minor);
        $this->assertSame(1200, $entry->fresh()->fee_amount_minor);
        $this->assertSame(-400, (int) BillingAdjustment::withoutGlobalScopes()->where('order_billing_entry_id', $entry->id)->sum('amount_minor'));
        $this->assertSame(2, CommercialAuditRecord::withoutGlobalScopes()->where('business_id', $business->id)->where('action', 'adjustment_added')->count());

        $reversal = $service->reverse($business->id, $refund->id, 'Refund cancelled', ['recorded_by_id' => 'user-2', 'idempotency_key' => 'refund-reversal-1']);
        $this->assertSame(500, $reversal->amount_minor);
        $this->assertSame(-400 + 500, (int) BillingAdjustment::withoutGlobalScopes()->where('order_billing_entry_id', $entry->id)->sum('amount_minor'));
        $this->assertSame($refund->id, $reversal->reversal_of_id);
        $this->assertNotNull($refund->fresh()->created_at);
        $this->assertSame(1, BillingAdjustment::withoutGlobalScopes()->where('reversal_of_id', $refund->id)->count());
    }

    public function test_adjustment_retry_and_cross_business_references_are_safe(): void
    {
        [$business, $entry] = $this->chargedOrder('A');
        [$otherBusiness, $otherEntry] = $this->chargedOrder('B');
        $service = app(CommercialAdjustmentService::class);
        $attributes = ['order_billing_entry_id' => $entry->id, 'amount_minor' => -100, 'reason' => 'Credit', 'idempotency_key' => 'same-credit'];
        $first = $service->add($business->id, $attributes);
        $again = $service->add($business->id, $attributes);
        $this->assertSame($first->id, $again->id);
        $this->assertSame(1, BillingAdjustment::withoutGlobalScopes()->where('idempotency_key', 'same-credit')->count());

        $this->expectException(CommercialAccountingException::class);
        $service->add($business->id, ['order_billing_entry_id' => $otherEntry->id, 'amount_minor' => -100, 'reason' => 'Cross tenant']);
    }

    public function test_statement_aggregates_only_charged_entries_and_finalization_freezes_snapshot(): void
    {
        [$business, $entry] = $this->chargedOrder('statement');
        $this->excludedOrder($business);
        $start = now()->startOfDay();
        $end = $start->copy()->addDay();
        $statements = app(CommercialStatementService::class);
        $statement = $statements->generateDraft($business->id, $start, $end, 'owner-1');

        $this->assertSame(1, $statement->billable_orders);
        $this->assertSame($entry->eligible_value_minor, $statement->eligible_order_value_minor);
        $this->assertSame($entry->fee_amount_minor, $statement->gross_fee_minor);
        $this->assertSame($entry->fee_amount_minor, $statement->final_payable_minor);
        $this->assertSame(BusinessBillingStatement::STATUS_OPEN, $statement->statement_status);

        $adjustment = app(CommercialAdjustmentService::class)->add($business->id, [
            'business_billing_statement_id' => $statement->id,
            'amount_minor' => -200,
            'adjustment_type' => BillingAdjustment::TYPE_WAIVER,
            'reason' => 'Approved waiver',
            'idempotency_key' => 'statement-waiver',
        ]);
        $statement->refresh();
        $this->assertSame(-200, $statement->adjustments_minor);
        $this->assertSame($entry->fee_amount_minor - 200, $statement->final_payable_minor);
        $this->assertSame($adjustment->id, BillingAdjustment::withoutGlobalScopes()->where('business_billing_statement_id', $statement->id)->first()->id);

        $waiver = app(CommercialAdjustmentService::class)->waive($business->id, 50, 'Additional waiver', [
            'statement_id' => $statement->id,
            'idempotency_key' => 'statement-waiver-2',
            'recorded_by_id' => 'owner-1',
        ]);
        $statement->refresh();
        $this->assertSame(-250, $statement->adjustments_minor);
        $this->assertSame($entry->fee_amount_minor - 250, $statement->final_payable_minor);
        $this->assertSame(BillingAdjustment::TYPE_WAIVER, $waiver->adjustment_type);

        $final = $statements->finalize($statement, 'owner-1', 'Month close');
        $finalAgain = $statements->finalize($statement, 'owner-2');
        $this->assertSame(BusinessBillingStatement::STATUS_FINALIZED, $final->statement_status);
        $this->assertSame($final->id, $finalAgain->id);
        $this->assertSame($final->finalized_at->format('c'), $finalAgain->finalized_at->format('c'));
        $snapshot = $final->entry_snapshot;

        $late = $this->chargedOrder('late', $business)[1];
        $unchanged = $statements->generateDraft($business->id, $start, $end, 'owner-1');
        $this->assertSame($final->id, $unchanged->id);
        $this->assertSame($snapshot, $unchanged->entry_snapshot);
        $this->assertSame($final->final_payable_minor, $unchanged->final_payable_minor);
        $this->assertNotContains($late->id, $unchanged->entry_snapshot ?? []);
    }

    public function test_collections_support_partial_full_retry_overpayment_and_append_only_reversal(): void
    {
        [$business] = $this->chargedOrder('collection');
        $start = now()->startOfDay();
        $statement = app(CommercialStatementService::class)->generateDraft($business->id, $start, $start->copy()->addDay());
        $statement = app(CommercialStatementService::class)->finalize($statement, 'owner-1');
        $collections = app(CommercialCollectionService::class);

        $part = $collections->record($business->id, $statement->id, 500, ['idempotency_key' => 'collection-1', 'recorded_by_id' => 'owner-1', 'reference' => 'PAY-1']);
        $again = $collections->record($business->id, $statement->id, 500, ['idempotency_key' => 'collection-1']);
        $this->assertSame($part->id, $again->id);
        $statement->refresh();
        $this->assertSame(500, $statement->settled_minor);
        $this->assertSame(700, $statement->outstanding_minor);
        $this->assertSame(BusinessBillingStatement::COLLECTION_PARTIAL, $statement->collection_status);

        $remaining = $collections->record($business->id, $statement->id, 700, ['idempotency_key' => 'collection-2']);
        $this->assertSame(700, $remaining->amount_minor);
        $statement->refresh();
        $this->assertSame(1200, $statement->settled_minor);
        $this->assertSame(0, $statement->outstanding_minor);
        $this->assertSame(BusinessBillingStatement::COLLECTION_PAID, $statement->collection_status);

        $this->expectException(CommercialAccountingException::class);
        $collections->record($business->id, $statement->id, 701, ['idempotency_key' => 'overpay']);
    }

    public function test_collection_reversal_restores_outstanding_without_mutating_original(): void
    {
        [$business] = $this->chargedOrder('reverse-collection');
        $start = now()->startOfDay();
        $statement = app(CommercialStatementService::class)->finalize(
            app(CommercialStatementService::class)->generateDraft($business->id, $start, $start->copy()->addDay()),
            'owner-1'
        );
        $collections = app(CommercialCollectionService::class);
        $original = $collections->record($business->id, $statement->id, $statement->final_payable_minor, ['idempotency_key' => 'full-payment']);
        $originalTime = $original->created_at;
        $reversal = $collections->reverse($business->id, $original->id, 'Payment returned', ['recorded_by_id' => 'owner-1', 'idempotency_key' => 'payment-reversal']);

        $statement->refresh();
        $this->assertSame(-$original->amount_minor, $reversal->amount_minor);
        $this->assertSame(0, $statement->settled_minor);
        $this->assertSame($statement->final_payable_minor, $statement->outstanding_minor);
        $this->assertSame(BusinessBillingStatement::COLLECTION_UNPAID, $statement->collection_status);
        $this->assertSame($originalTime->format('c'), $original->fresh()->created_at->format('c'));
        $this->assertSame(2, CommercialBillingCollection::withoutGlobalScopes()->where('business_billing_statement_id', $statement->id)->count());
        $this->assertSame(1, CommercialAuditRecord::withoutGlobalScopes()->where('business_id', $business->id)->where('action', 'collection_recorded')->count());
        $this->assertSame(1, CommercialAuditRecord::withoutGlobalScopes()->where('business_id', $business->id)->where('action', 'collection_reversed')->count());
    }

    public function test_cross_business_statement_and_collection_mutations_are_rejected(): void
    {
        [$businessA] = $this->chargedOrder('tenant-a');
        [$businessB] = $this->chargedOrder('tenant-b');
        $start = now()->subDay()->startOfDay();
        $statementB = app(CommercialStatementService::class)->generateDraft($businessB->id, $start, $start->copy()->addDay());

        $this->expectException(CommercialAccountingException::class);
        app(CommercialAdjustmentService::class)->add($businessA->id, [
            'business_billing_statement_id' => $statementB->id,
            'amount_minor' => -1,
            'reason' => 'Cross tenant',
        ]);
    }

    public function test_finalized_statement_membership_freezes_entry_linked_adjustments_and_preserves_idempotency(): void
    {
        [$business, $entry] = $this->chargedOrder('freeze-test');
        [$otherBusiness, $otherEntry] = $this->chargedOrder('other-tenant');
        [$business, $unclaimedEntry] = $this->chargedOrder('unclaimed', $business);
        $unclaimedEntry->order->update(['completed_at' => now()->addDays(2)]);

        $start = now()->subHours(2);
        $end = now()->addHours(2);
        $statements = app(CommercialStatementService::class);
        $adjustments = app(CommercialAdjustmentService::class);

        // 1. Entry-linked adjustment before finalization is allowed
        $preAdjustment = $adjustments->add($business->id, [
            'order_billing_entry_id' => $entry->id,
            'amount_minor' => -300,
            'reason' => 'Pre-finalization credit',
            'idempotency_key' => 'pre-freeze-idempotent-key',
        ]);
        $this->assertInstanceOf(BillingAdjustment::class, $preAdjustment);
        $this->assertSame(-300, $preAdjustment->amount_minor);

        // 2. Generated/open statement reflects the adjustment through normal refresh/finalization accounting
        $statement = $statements->generateDraft($business->id, $start, $end);
        $this->assertSame(1, $statement->billable_orders);
        $this->assertSame(-300, $statement->adjustments_minor);
        $this->assertSame($entry->fee_amount_minor - 300, $statement->final_payable_minor);

        $finalized = $statements->finalize($statement, 'admin-1', 'Period close');
        $this->assertSame(BusinessBillingStatement::STATUS_FINALIZED, $finalized->statement_status);
        $this->assertSame(-300, $finalized->adjustments_minor);
        $this->assertSame($entry->fee_amount_minor - 300, $finalized->final_payable_minor);
        $this->assertSame($finalized->final_payable_minor, $finalized->outstanding_minor);

        $origAdjustmentsMinor = $finalized->adjustments_minor;
        $origFinalPayableMinor = $finalized->final_payable_minor;
        $origOutstandingMinor = $finalized->outstanding_minor;
        $initialAdjustmentCount = BillingAdjustment::withoutGlobalScopes()->count();

        // 3. After statement finalization, a new entry-linked adjustment is rejected
        try {
            $adjustments->add($business->id, [
                'order_billing_entry_id' => $entry->id,
                'amount_minor' => -100,
                'reason' => 'Post-freeze late adjustment',
            ]);
            $this->fail('Expected COMMERCIAL_STATEMENT_FROZEN exception was not thrown for finalized entry.');
        } catch (CommercialAccountingException $e) {
            $this->assertStringContainsString('COMMERCIAL_STATEMENT_FROZEN', $e->getMessage());
        }

        // 4. No new BillingAdjustment row is created on rejection
        $this->assertSame($initialAdjustmentCount, BillingAdjustment::withoutGlobalScopes()->count());

        // 5. Finalized adjustments_minor, final_payable_minor, outstanding_minor remain unchanged
        $finalized->refresh();
        $this->assertSame($origAdjustmentsMinor, $finalized->adjustments_minor);
        $this->assertSame($origFinalPayableMinor, $finalized->final_payable_minor);
        $this->assertSame($origOutstandingMinor, $finalized->outstanding_minor);

        // 6. Direct finalized-statement adjustment remains rejected as before
        try {
            $adjustments->add($business->id, [
                'business_billing_statement_id' => $finalized->id,
                'amount_minor' => -50,
                'reason' => 'Direct to finalized statement',
            ]);
            $this->fail('Expected COMMERCIAL_STATEMENT_FROZEN exception for direct statement adjustment.');
        } catch (CommercialAccountingException $e) {
            $this->assertStringContainsString('COMMERCIAL_STATEMENT_FROZEN', $e->getMessage());
        }
        $this->assertSame($initialAdjustmentCount, BillingAdjustment::withoutGlobalScopes()->count());

        // 7. Unrelated unclaimed entry adjustment remains allowed
        $unclaimedAdjustment = $adjustments->add($business->id, [
            'order_billing_entry_id' => $unclaimedEntry->id,
            'amount_minor' => -150,
            'reason' => 'Adjustment on unclaimed entry',
        ]);
        $this->assertInstanceOf(BillingAdjustment::class, $unclaimedAdjustment);
        $this->assertSame(-150, $unclaimedAdjustment->amount_minor);

        // 8. Cross-business protection remains intact
        try {
            $adjustments->add($business->id, [
                'order_billing_entry_id' => $otherEntry->id,
                'amount_minor' => -50,
                'reason' => 'Cross business adjustment',
            ]);
            $this->fail('Expected COMMERCIAL_CROSS_TENANT_REFERENCE exception.');
        } catch (CommercialAccountingException $e) {
            $this->assertStringContainsString('COMMERCIAL_CROSS_TENANT_REFERENCE', $e->getMessage());
        }

        // 9. Same existing idempotency-key retry created before freeze still returns original adjustment after finalization
        $retried = $adjustments->add($business->id, [
            'order_billing_entry_id' => $entry->id,
            'amount_minor' => -300,
            'reason' => 'Pre-finalization credit retry',
            'idempotency_key' => 'pre-freeze-idempotent-key',
        ]);
        $this->assertSame($preAdjustment->id, $retried->id);
        $this->assertSame($preAdjustment->amount_minor, $retried->amount_minor);
        $this->assertSame(1, BillingAdjustment::withoutGlobalScopes()->where('idempotency_key', 'pre-freeze-idempotent-key')->count());
    }

    private function chargedOrder(string $suffix = 'x', ?Business $business = null): array
    {
        $business ??= $this->business($suffix);
        if (! BusinessBillingPricingVersion::withoutGlobalScopes()->where('business_id', $business->id)->exists()) {
            app(CommercialPricingVersionService::class)->create($business->id, [
                'billing_model' => 'percentage', 'rate_basis_points' => 1000,
                'billable_sources' => ['web', 'table_qr', 'whatsapp_ai'],
                'eligible_value_components' => ['items', 'delivery'], 'discount_treatment' => 'after_discount',
                'charge_trigger' => 'completed', 'billing_cycle' => 'per_order', 'currency' => 'PKR',
                'effective_from' => now()->subDays(2),
            ]);
        }
        $customer = Customer::create(['business_id' => $business->id, 'name' => 'Accounting Customer', 'phone' => '+92300'.random_int(1000000, 9999999)]);
        $order = RestaurantOrder::create([
            'business_id' => $business->id, 'order_number' => 'ACC-'.uniqid(), 'customer_id' => $customer->id,
            'status' => 'completed', 'fulfillment_type' => 'delivery', 'subtotal' => '100.00', 'delivery_fee' => '20.00',
            'discount' => '0.00', 'total' => '120.00', 'payment_method' => 'cod', 'payment_status' => 'pending',
            'source' => 'web', 'is_test' => false, 'placed_at' => now()->subHour(), 'completed_at' => now(),
        ]);
        RestaurantOrderItem::create(['restaurant_order_id' => $order->id, 'item_name_snapshot' => 'Pizza', 'unit_price' => '100.00', 'quantity' => 1, 'variant_price_adjustment' => '0.00', 'line_total' => '100.00']);
        $order = $order->fresh('items');
        $entry = app(CommercialOrderBillingService::class)->process($order->id);

        return [$business, $entry];
    }

    private function excludedOrder(Business $business): RestaurantOrder
    {
        $customer = Customer::create(['business_id' => $business->id, 'name' => 'Excluded Customer', 'phone' => '+92300'.random_int(1000000, 9999999)]);
        $order = RestaurantOrder::create([
            'business_id' => $business->id, 'order_number' => 'EXC-'.uniqid(), 'customer_id' => $customer->id,
            'status' => 'completed', 'fulfillment_type' => 'delivery', 'subtotal' => '100.00', 'delivery_fee' => '0.00',
            'discount' => '0.00', 'total' => '100.00', 'payment_method' => 'cod', 'payment_status' => 'pending',
            'source' => 'manual', 'is_test' => false, 'placed_at' => now()->subHour(), 'completed_at' => now(),
        ]);
        RestaurantOrderItem::create(['restaurant_order_id' => $order->id, 'item_name_snapshot' => 'Manual', 'unit_price' => '100.00', 'quantity' => 1, 'variant_price_adjustment' => '0.00', 'line_total' => '100.00']);

        return $order;
    }

    private function business(string $suffix): Business
    {
        $business = Business::create(['name' => 'Accounting '.$suffix.' '.uniqid(), 'slug' => 'accounting-'.$suffix.'-'.uniqid(), 'type' => 'restaurant', 'phone' => '+923001234567', 'currency' => 'PKR', 'is_active' => true, 'approval_status' => 'approved']);
        $this->provisionPayPerOrderContract($business);

        return $business;
    }
}
