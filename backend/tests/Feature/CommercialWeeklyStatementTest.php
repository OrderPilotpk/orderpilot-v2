<?php

namespace Tests\Feature;

use App\Domain\CommercialBilling\CommercialAccountingException;
use App\Domain\CommercialBilling\CommercialOrderBillingService;
use App\Domain\CommercialBilling\CommercialPricingVersionService;
use App\Domain\CommercialBilling\CommercialStatementService;
use App\Models\Business;
use App\Models\BusinessBillingStatement;
use App\Models\BusinessBillingStatementItem;
use App\Models\CommercialAuditRecord;
use App\Models\Customer;
use App\Models\OrderBillingEntry;
use App\Models\RestaurantOrder;
use App\Models\RestaurantOrderItem;
use Carbon\Carbon;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

class CommercialWeeklyStatementTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_weekly_command_finalizes_only_the_completed_business_local_week_with_half_open_boundaries_and_is_idempotent(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-10-07 12:00:00 UTC'));
        config()->set('commercial_billing.payment_terms_days', 5);
        $business = $this->business('Asia/Karachi');
        $this->pricing($business, Carbon::parse('2026-09-01 00:00:00 UTC'));

        $periodStart = Carbon::parse('2026-09-27 19:00:00 UTC'); // Monday 00:00 in Asia/Karachi.
        $periodEnd = Carbon::parse('2026-10-04 19:00:00 UTC');
        $atStart = $this->chargedOrder($business, $periodStart, 'at-start');
        $beforeEnd = $this->chargedOrder($business, $periodEnd->copy()->subSecond(), 'before-end');
        $atEnd = $this->chargedOrder($business, $periodEnd, 'at-end');

        $this->assertSame(0, Artisan::call('commercial:generate-statements', ['--business' => $business->id]));
        $statement = BusinessBillingStatement::withoutGlobalScopes()->where('business_id', $business->id)->sole();

        $this->assertSame(BusinessBillingStatement::STATUS_FINALIZED, $statement->statement_status);
        $this->assertSame('system', $statement->finalized_by_type);
        $this->assertNull($statement->finalized_by_id);
        $this->assertSame('system', CommercialAuditRecord::withoutGlobalScopes()->where('business_id', $business->id)->where('action', 'statement_finalized')->value('actor_type'));
        $this->assertNull(CommercialAuditRecord::withoutGlobalScopes()->where('business_id', $business->id)->where('action', 'statement_finalized')->value('actor_id'));
        $this->assertTrue($statement->period_start->equalTo($periodStart));
        $this->assertTrue($statement->period_end->equalTo($periodEnd));
        $this->assertTrue($statement->due_at->equalTo($periodEnd->copy()->addDays(5)));
        $this->assertSame(2, $statement->billable_orders);
        $this->assertEqualsCanonicalizing([$atStart->id, $beforeEnd->id], $statement->items()->pluck('order_billing_entry_id')->all());
        $this->assertFalse($statement->items()->where('order_billing_entry_id', $atEnd->id)->exists());
        $firstFinalizedAt = $statement->finalized_at->toIso8601String();

        $this->assertSame(0, Artisan::call('commercial:generate-statements', ['--business' => $business->id]));
        $this->assertSame(1, BusinessBillingStatement::withoutGlobalScopes()->where('business_id', $business->id)->count());
        $this->assertSame(2, BusinessBillingStatementItem::withoutGlobalScopes()->where('business_billing_statement_id', $statement->id)->count());
        $this->assertSame($firstFinalizedAt, $statement->fresh()->finalized_at->toIso8601String());

        $this->assertSame(0, Artisan::call('commercial:generate-statements', ['--business' => $business->id, '--period' => '2026-10-05']));
        $this->assertStringContainsString('still open', Artisan::output());
        $this->assertSame(1, BusinessBillingStatement::withoutGlobalScopes()->where('business_id', $business->id)->count());
    }

    public function test_weekly_command_skips_new_statement_issuance_for_paused_businesses(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-10-07 12:00:00 UTC'));
        $business = $this->business('Asia/Karachi');
        $business->update(['commercial_billing_status' => 'paused']);
        $this->pricing($business, Carbon::parse('2026-09-01 00:00:00 UTC'));
        $olderEntry = $this->chargedOrder($business, Carbon::parse('2026-09-24 12:00:00 UTC'), 'paused-older');
        $entry = $this->chargedOrder($business, Carbon::parse('2026-10-01 12:00:00 UTC'), 'paused');

        $this->assertSame(0, Artisan::call('commercial:generate-statements', ['--business' => $business->id]));

        $this->assertSame(OrderBillingEntry::STATUS_CHARGED, $olderEntry->billing_status);
        $this->assertSame(OrderBillingEntry::STATUS_CHARGED, $entry->billing_status);
        $this->assertSame(0, BusinessBillingStatement::withoutGlobalScopes()->where('business_id', $business->id)->count());
    }

    public function test_reactivated_business_recovers_skipped_periods_oldest_first(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-10-07 12:00:00 UTC'));
        $business = $this->business('Asia/Karachi');
        $business->update(['commercial_billing_status' => 'paused']);
        $this->pricing($business, Carbon::parse('2026-09-01 00:00:00 UTC'));

        foreach (['2026-09-09', '2026-09-16', '2026-09-23'] as $index => $localDate) {
            $this->chargedOrder($business, Carbon::parse($localDate.' 12:00:00', 'Asia/Karachi')->utc(), 'recovery-'.$index);
        }

        $this->assertSame(0, Artisan::call('commercial:generate-statements', ['--business' => $business->id]));
        $business->update(['commercial_billing_status' => 'active']);
        $this->assertSame(0, Artisan::call('commercial:generate-statements', ['--business' => $business->id]));

        $statements = BusinessBillingStatement::withoutGlobalScopes()
            ->where('business_id', $business->id)
            ->orderBy('period_start')
            ->get();
        $this->assertCount(3, $statements);
        $this->assertEquals([
            Carbon::parse('2026-09-07 00:00:00', 'Asia/Karachi')->utc(),
            Carbon::parse('2026-09-14 00:00:00', 'Asia/Karachi')->utc(),
            Carbon::parse('2026-09-21 00:00:00', 'Asia/Karachi')->utc(),
        ], $statements->pluck('period_start')->all());
        $this->assertTrue(str_ends_with($statements[0]->statement_number, '-0001'));
        $this->assertTrue(str_ends_with($statements[1]->statement_number, '-0002'));
        $this->assertTrue(str_ends_with($statements[2]->statement_number, '-0003'));
        $this->assertSame([1, 1, 1], $statements->pluck('billable_orders')->all());
    }

    public function test_default_recovery_is_bounded_and_idempotent_across_runs(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-11-18 12:00:00 UTC'));
        $business = $this->business('UTC');
        $this->pricing($business, Carbon::parse('2026-09-01 00:00:00 UTC'));
        $periodStarts = collect(['2026-09-28', '2026-10-05', '2026-10-12', '2026-10-19', '2026-10-26', '2026-11-02'])
            ->map(fn (string $date): Carbon => Carbon::parse($date.' 00:00:00 UTC'));

        foreach ($periodStarts as $index => $periodStart) {
            $this->chargedOrder($business, $periodStart->copy()->addDay(), 'bounded-'.$index);
        }

        $this->assertSame(0, Artisan::call('commercial:generate-statements', ['--business' => $business->id]));
        $firstRunStatements = BusinessBillingStatement::withoutGlobalScopes()
            ->where('business_id', $business->id)
            ->orderBy('period_start')
            ->get();
        $this->assertCount(4, $firstRunStatements);
        $this->assertEquals($periodStarts->take(4)->all(), $firstRunStatements->pluck('period_start')->all());
        $this->assertSame(4, BusinessBillingStatementItem::withoutGlobalScopes()->where('business_id', $business->id)->count());

        $this->assertSame(0, Artisan::call('commercial:generate-statements', ['--business' => $business->id]));
        $this->assertSame(6, BusinessBillingStatement::withoutGlobalScopes()->where('business_id', $business->id)->count());
        $this->assertSame(6, BusinessBillingStatementItem::withoutGlobalScopes()->where('business_id', $business->id)->count());
        $feeTotal = (int) BusinessBillingStatement::withoutGlobalScopes()->where('business_id', $business->id)->sum('gross_fee_minor');

        $this->assertSame(0, Artisan::call('commercial:generate-statements', ['--business' => $business->id]));
        $this->assertSame(6, BusinessBillingStatement::withoutGlobalScopes()->where('business_id', $business->id)->count());
        $this->assertSame(6, BusinessBillingStatementItem::withoutGlobalScopes()->where('business_id', $business->id)->count());
        $this->assertSame($feeTotal, (int) BusinessBillingStatement::withoutGlobalScopes()->where('business_id', $business->id)->sum('gross_fee_minor'));
    }

    public function test_default_recovery_skips_empty_closed_weeks_and_current_open_week(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-10-07 12:00:00 UTC'));
        $business = $this->business('Asia/Karachi');
        $this->pricing($business, Carbon::parse('2026-09-01 00:00:00 UTC'));
        $currentEntry = $this->chargedOrder($business, Carbon::parse('2026-10-06 12:00:00', 'Asia/Karachi')->utc(), 'current-open-week');

        $this->assertSame(0, Artisan::call('commercial:generate-statements', ['--business' => $business->id]));

        $this->assertSame(OrderBillingEntry::STATUS_CHARGED, $currentEntry->billing_status);
        $this->assertSame(0, BusinessBillingStatement::withoutGlobalScopes()->where('business_id', $business->id)->count());
        $this->assertFalse($currentEntry->statementItem()->exists());
    }

    public function test_explicit_period_remains_exact_and_does_not_recover_unrelated_backlog(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-10-21 12:00:00 UTC'));
        $business = $this->business('UTC');
        $this->pricing($business, Carbon::parse('2026-09-01 00:00:00 UTC'));
        foreach (['2026-09-29', '2026-10-06', '2026-10-13'] as $index => $completedAt) {
            $this->chargedOrder($business, Carbon::parse($completedAt.' 12:00:00 UTC'), 'exact-'.$index);
        }

        $this->assertSame(0, Artisan::call('commercial:generate-statements', [
            '--business' => $business->id,
            '--period' => '2026-10-05',
        ]));

        $statement = BusinessBillingStatement::withoutGlobalScopes()->where('business_id', $business->id)->sole();
        $this->assertTrue($statement->period_start->equalTo(Carbon::parse('2026-10-05 00:00:00 UTC')));
        $this->assertTrue($statement->period_end->equalTo(Carbon::parse('2026-10-12 00:00:00 UTC')));
        $this->assertSame(1, $statement->billable_orders);
        $this->assertSame(2, OrderBillingEntry::withoutGlobalScopes()
            ->where('business_id', $business->id)
            ->whereDoesntHave('statementItem')
            ->count());
    }

    public function test_pausing_business_does_not_invalidate_existing_finalized_statement_or_outstanding_balance(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-10-07 12:00:00 UTC'));
        $business = $this->business('UTC');
        $this->pricing($business, now()->subWeek());
        $this->chargedOrder($business, now()->subMinutes(30), 'before-pause');
        $statement = app(CommercialStatementService::class)->finalize(
            app(CommercialStatementService::class)->generateDraft($business->id, now()->subHour(), now()->subMinute()),
            'admin-1',
            'Finalize before pause',
        );
        $outstandingBeforePause = $statement->outstanding_minor;

        $business->update(['commercial_billing_status' => 'paused']);

        $freshStatement = $statement->fresh();
        $this->assertSame(BusinessBillingStatement::STATUS_FINALIZED, $freshStatement->statement_status);
        $this->assertSame($outstandingBeforePause, $freshStatement->outstanding_minor);
        $this->assertNotNull($freshStatement->finalized_at);
    }

    public function test_overlapping_finalization_fails_clearly_and_finalized_membership_remains_immutable(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-10-07 12:00:00 UTC'));
        $business = $this->business('UTC');
        $this->pricing($business, now()->subWeek());
        $entry = $this->chargedOrder($business, now()->subMinutes(30), 'original');
        $service = app(CommercialStatementService::class);
        $first = $service->generateDraft($business->id, now()->subHours(2), now()->subMinute());
        $overlap = $service->generateDraft($business->id, now()->subHour(), now());

        $finalized = $service->finalize($first, 'admin-1', 'First close');
        $this->assertSame([$entry->id], $finalized->items()->pluck('order_billing_entry_id')->all());
        $this->assertSame([$entry->id], $finalized->entry_snapshot);
        $this->assertNotNull($finalized->due_at);

        $refreshedOverlap = $service->refreshOpen($overlap->fresh());
        $this->assertSame(0, $refreshedOverlap->billable_orders);
        $this->assertSame([], $refreshedOverlap->entry_snapshot);
        $this->assertNull($refreshedOverlap->due_at);

        try {
            $service->finalize($overlap, 'admin-2', 'Overlapping close');
            $this->fail('Overlapping finalization should not succeed.');
        } catch (CommercialAccountingException $exception) {
            $this->assertStringContainsString('COMMERCIAL_STATEMENT_ENTRY_ALREADY_CLAIMED', $exception->getMessage());
        }
        $this->assertSame(BusinessBillingStatement::STATUS_OPEN, $overlap->fresh()->statement_status);
        $this->assertSame(1, BusinessBillingStatementItem::withoutGlobalScopes()->where('order_billing_entry_id', $entry->id)->count());

        $unchanged = $service->refreshOpen($finalized->fresh());
        $this->assertSame([$entry->id], $unchanged->entry_snapshot);
        $this->assertSame([$entry->id], $unchanged->items()->pluck('order_billing_entry_id')->all());
    }

    public function test_database_unique_constraint_rejects_a_second_statement_claim(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-10-07 12:00:00 UTC'));
        $business = $this->business('UTC');
        $this->pricing($business, now()->subWeek());
        $entry = $this->chargedOrder($business, now()->subMinutes(30), 'unique');
        $service = app(CommercialStatementService::class);
        $first = $service->finalize($service->generateDraft($business->id, now()->subHour(), now()));
        $second = $service->generateDraft($business->id, now()->subMinutes(30), now()->addHours(2));

        try {
            // Isolate the expected constraint violation in a savepoint so PostgreSQL's
            // transaction-abort behavior does not poison the enclosing feature test.
            \Illuminate\Support\Facades\DB::transaction(function () use ($second, $entry, $business): void {
                BusinessBillingStatementItem::withoutGlobalScopes()->create([
                    'business_billing_statement_id' => $second->id,
                    'order_billing_entry_id' => $entry->id,
                    'business_id' => $business->id,
                    'restaurant_order_id' => $entry->restaurant_order_id,
                    'order_number_snapshot' => $entry->order_number_snapshot,
                    'eligible_value_minor' => $entry->eligible_value_minor,
                    'fee_amount_minor' => $entry->fee_amount_minor,
                    'currency' => $entry->currency,
                ]);
            });
            $this->fail('The database must reject a duplicate finalized statement claim.');
        } catch (QueryException $exception) {
            $this->assertStringContainsString('unique', strtolower($exception->getMessage()));
        }

        $this->assertSame(1, BusinessBillingStatementItem::withoutGlobalScopes()->where('order_billing_entry_id', $entry->id)->count());
        $this->assertSame($first->id, BusinessBillingStatementItem::withoutGlobalScopes()->where('order_billing_entry_id', $entry->id)->value('business_billing_statement_id'));
    }

    public function test_weekly_command_continues_after_one_business_fails_and_returns_failure(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-10-07 12:00:00 UTC'));
        $periodStart = Carbon::parse('2026-09-28 00:00:00 UTC');
        $periodEnd = $periodStart->copy()->addWeek();
        $failingBusiness = $this->business('UTC');
        $successfulBusiness = $this->business('UTC');
        $this->pricing($failingBusiness, $periodStart->copy()->subWeek());
        $this->pricing($successfulBusiness, $periodStart->copy()->subWeek());
        $this->chargedOrder($failingBusiness, $periodStart->copy()->addDay(), 'conflict');
        $this->chargedOrder($successfulBusiness, $periodStart->copy()->addDay(), 'success');

        $failingBusiness->update(['timezone' => 'Invalid/Timezone']);

        $this->assertSame(1, Artisan::call('commercial:generate-statements', ['--period' => '2026-09-28']));
        $output = Artisan::output();
        $this->assertStringContainsString("Failed {$failingBusiness->id}", $output);
        $this->assertStringContainsString('success=1', $output);
        $this->assertStringContainsString('failed=1', $output);
        $this->assertSame(BusinessBillingStatement::STATUS_FINALIZED, BusinessBillingStatement::withoutGlobalScopes()
            ->where('business_id', $successfulBusiness->id)
            ->where('period_start', $periodStart)
            ->where('period_end', $periodEnd)
            ->value('statement_status'));
    }

    public function test_manual_finalization_records_the_actual_user_actor(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-10-07 12:00:00 UTC'));
        $business = $this->business('UTC');
        $this->pricing($business, now()->subWeek());
        $this->chargedOrder($business, now()->subMinutes(30), 'manual-actor');

        $final = app(CommercialStatementService::class)->finalize(
            app(CommercialStatementService::class)->generateDraft($business->id, now()->subHour(), now()->subMinute()),
            'superadmin-1',
            'Manual close',
        );

        $this->assertSame('user', $final->finalized_by_type);
        $this->assertSame('superadmin-1', $final->finalized_by_id);
        $audit = CommercialAuditRecord::withoutGlobalScopes()->where('business_id', $business->id)->where('action', 'statement_finalized')->sole();
        $this->assertSame('user', $audit->actor_type);
        $this->assertSame('superadmin-1', $audit->actor_id);
    }

    private function business(string $timezone): Business
    {
        $business = Business::create([
            'name' => 'Weekly Billing '.uniqid(), 'slug' => 'weekly-billing-'.uniqid(),
            'type' => 'restaurant', 'phone' => '+923001234567', 'currency' => 'PKR',
            'timezone' => $timezone, 'is_active' => true, 'approval_status' => 'approved',
        ]);
        $this->provisionPayPerOrderContract($business);

        return $business;
    }

    private function pricing(Business $business, Carbon $effectiveFrom): void
    {
        app(CommercialPricingVersionService::class)->create($business->id, [
            'billing_model' => 'percentage', 'rate_basis_points' => 1000,
            'billable_sources' => ['web'], 'eligible_value_components' => ['items'],
            'discount_treatment' => 'after_discount', 'charge_trigger' => 'completed',
            'billing_cycle' => 'per_order', 'currency' => 'PKR', 'effective_from' => $effectiveFrom,
        ]);
    }

    private function chargedOrder(Business $business, Carbon $completedAt, string $suffix): OrderBillingEntry
    {
        $customer = Customer::create(['business_id' => $business->id, 'name' => 'Weekly Customer', 'phone' => '+92300'.random_int(1000000, 9999999)]);
        $order = RestaurantOrder::create([
            'business_id' => $business->id, 'customer_id' => $customer->id,
            'order_number' => 'WEEK-'.$suffix.'-'.uniqid(), 'status' => 'completed',
            'fulfillment_type' => 'delivery', 'subtotal' => '100.00', 'delivery_fee' => '0.00',
            'discount' => '0.00', 'total' => '100.00', 'payment_method' => 'cod',
            'payment_status' => 'pending', 'source' => 'web', 'is_test' => false,
            'placed_at' => $completedAt->copy()->subHour(), 'completed_at' => $completedAt,
        ]);
        RestaurantOrderItem::create([
            'restaurant_order_id' => $order->id, 'item_name_snapshot' => 'Meal',
            'unit_price' => '100.00', 'quantity' => 1, 'variant_price_adjustment' => '0.00',
            'line_total' => '100.00',
        ]);

        return app(CommercialOrderBillingService::class)->process($order->id);
    }
}
