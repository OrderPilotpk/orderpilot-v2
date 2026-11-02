<?php

namespace Tests\Feature;

use App\Domain\AI\Accounting\BusinessAiBillingAccountService;
use App\Models\AiProviderCall;
use App\Models\AiSpendReservation;
use App\Models\Business;
use App\Models\BusinessAiBillingSetting;
use App\Models\BusinessAiBudgetEntry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * The AI balance snapshot runs inside the spend lock on every bot reply. It must cost the same few queries
 * whether the business has 3 calls or 300, and give exactly the totals the old row-by-row sum gave.
 */
class AiBalanceSnapshotQueryTest extends TestCase
{
    use RefreshDatabase;

    private function business(): Business
    {
        $business = Business::create(['name' => 'Balance Test', 'slug' => 'balance-'.uniqid(), 'type' => 'restaurant', 'phone' => '+923001234567']);
        BusinessAiBillingSetting::create(['business_id' => $business->id, 'billing_type' => 'prepaid', 'hard_stop_enabled' => true]);
        BusinessAiBudgetEntry::create(['business_id' => $business->id, 'entry_type' => 'top_up', 'amount_minor' => 100000]);

        return $business;
    }

    private function makeCall(Business $business, string $amount, array $overrides = []): AiProviderCall
    {
        return AiProviderCall::create(array_merge([
            'business_id' => $business->id, 'provider' => 'bedrock', 'provider_mode' => 'managed', 'call_type' => 'converse',
            'requested_model' => 'haiku', 'status' => 'success', 'cost_status' => 'calculated', 'financial_status' => 'calculated',
            'billable_ai_total_pkr' => $amount, 'started_at' => now(),
        ], $overrides));
    }

    /** @return array{0: array, 1: int} the snapshot and the number of queries it ran */
    private function measure(Business $business): array
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $snapshot = app(BusinessAiBillingAccountService::class)->snapshot($business->id);
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        return [$snapshot, count($queries)];
    }

    public function test_consumed_is_the_exact_sum_of_billable_calls_and_ignores_the_rest(): void
    {
        $business = $this->business();
        $this->makeCall($business, '0.100000000001');
        $this->makeCall($business, '0.200000000002');
        $this->makeCall($business, '5', ['provider_mode' => 'business_api']);
        $this->makeCall($business, '7', ['financial_status' => 'unresolved_fx']);
        $this->makeCall($business, '9', ['metering_state' => 'prepared']);

        [$snapshot] = $this->measure($business);

        $this->assertSame('0.300000000003', $snapshot['consumed']);
        $this->assertSame('1000.000000000000', $snapshot['allocated_budget']);
        $this->assertSame('999.699999999997', $snapshot['remaining_balance']);
    }

    public function test_active_reservations_are_summed_in_the_database(): void
    {
        $business = $this->business();
        foreach (['1.5', '2.25'] as $amount) {
            AiSpendReservation::create([
                'business_id' => $business->id, 'provider' => 'bedrock', 'provider_mode' => 'managed', 'billing_type' => 'prepaid',
                'status' => AiSpendReservation::STATUS_ACTIVE, 'reserved_amount_pkr' => $amount, 'expires_at' => now()->addMinutes(10),
            ]);
        }

        [$snapshot] = $this->measure($business);

        $this->assertSame('3.750000000000', $snapshot['active_reservations']);
        $this->assertSame('996.250000000000', $snapshot['available_to_authorize']);
    }

    public function test_an_empty_history_gives_zero(): void
    {
        [$snapshot] = $this->measure($this->business());

        $this->assertSame('0.000000000000', $snapshot['consumed']);
        $this->assertSame('0.000000000000', $snapshot['active_reservations']);
    }

    public function test_the_number_of_queries_does_not_grow_with_the_history(): void
    {
        $business = $this->business();
        foreach (range(1, 3) as $i) {
            $this->makeCall($business, '0.01');
        }
        [, $few] = $this->measure($business);

        foreach (range(1, 300) as $i) {
            $this->makeCall($business, '0.01');
        }
        [$snapshot, $many] = $this->measure($business);

        $this->assertSame($few, $many, 'the same queries for 3 calls and 303 calls');
        $this->assertSame('3.030000000000', $snapshot['consumed']);
    }

    public function test_the_spend_sum_index_exists(): void
    {
        $this->assertTrue(Schema::hasIndex('ai_provider_calls', 'aipc_business_financial_started_idx'));
    }
}
