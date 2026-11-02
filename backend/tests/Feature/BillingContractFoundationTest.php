<?php

namespace Tests\Feature;

use App\Domain\Billing\BillingContractResolver;
use App\Domain\Billing\BillingContractService;
use App\Models\Business;
use App\Models\BusinessBillingContract;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use LogicException;
use Tests\TestCase;

class BillingContractFoundationTest extends TestCase
{
    use RefreshDatabase;

    public function test_schema_has_required_columns_index_and_foreign_keys(): void
    {
        $this->assertTrue(Schema::hasColumns('business_billing_contracts', [
            'id', 'business_id', 'billing_model', 'effective_from', 'effective_until',
            'created_by', 'reason', 'created_at', 'updated_at',
        ]));

        $indexes = collect(Schema::getIndexes('business_billing_contracts'));
        $this->assertTrue($indexes->contains(fn (array $index): bool => $index['columns'] === ['business_id', 'effective_from', 'effective_until']));

        $foreignKeys = collect(Schema::getForeignKeys('business_billing_contracts'));
        $this->assertTrue($foreignKeys->contains(fn (array $key): bool => $key['columns'] === ['business_id'] && $key['foreign_table'] === 'businesses'));
        $this->assertTrue($foreignKeys->contains(fn (array $key): bool => $key['columns'] === ['created_by'] && $key['foreign_table'] === 'users'));
    }

    public function test_valid_pay_per_order_contract_can_be_created(): void
    {
        $business = $this->business('ppo');
        $actor = User::factory()->create();
        $from = Carbon::parse('2026-01-01 00:00:00 UTC');
        $until = Carbon::parse('2026-07-01 00:00:00 UTC');

        $contract = $this->contracts()->create(
            $business->id,
            BusinessBillingContract::MODEL_PAY_PER_ORDER,
            $from,
            'Initial commercial contract',
            $until,
            $actor->id,
        );

        $this->assertSame($business->id, $contract->business_id);
        $this->assertSame($business->id, $contract->business->id);
        $this->assertSame(BusinessBillingContract::MODEL_PAY_PER_ORDER, $contract->billing_model);
        $this->assertTrue($contract->effective_from->equalTo($from));
        $this->assertTrue($contract->effective_until->equalTo($until));
        $this->assertSame('Initial commercial contract', $contract->reason);
        $this->assertSame($actor->id, $contract->created_by);
    }

    public function test_valid_monthly_subscription_contract_can_be_created(): void
    {
        $business = $this->business('monthly');

        $contract = $this->contracts()->create(
            $business->id,
            BusinessBillingContract::MODEL_MONTHLY_SUBSCRIPTION,
            Carbon::parse('2026-07-01 00:00:00 UTC'),
            'Approved monthly billing model',
        );

        $this->assertSame(BusinessBillingContract::MODEL_MONTHLY_SUBSCRIPTION, $contract->billing_model);
        $this->assertNull($contract->effective_until);
    }

    public function test_invalid_billing_models_are_rejected(): void
    {
        $business = $this->business('invalid-model');

        foreach (['percentage', 'weekly', 'pro', 'random-string'] as $billingModel) {
            try {
                $this->contracts()->create($business->id, $billingModel, now(), 'Invalid model test');
                $this->fail("Billing model {$billingModel} should have been rejected.");
            } catch (InvalidArgumentException $exception) {
                $this->assertStringContainsString('BILLING_CONTRACT_MODEL_INVALID', $exception->getMessage());
            }
        }

        $this->assertSame(0, BusinessBillingContract::withoutGlobalScopes()->where('business_id', $business->id)->count());
    }

    public function test_zero_length_range_is_rejected(): void
    {
        $business = $this->business('zero-range');
        $at = Carbon::parse('2026-01-01 00:00:00 UTC');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('BILLING_CONTRACT_PERIOD_INVALID');
        $this->contracts()->create($business->id, BusinessBillingContract::MODEL_PAY_PER_ORDER, $at, 'Zero range', $at->copy());
    }

    public function test_reverse_range_is_rejected(): void
    {
        $business = $this->business('reverse-range');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('BILLING_CONTRACT_PERIOD_INVALID');
        $this->contracts()->create(
            $business->id,
            BusinessBillingContract::MODEL_PAY_PER_ORDER,
            Carbon::parse('2026-07-01 00:00:00 UTC'),
            'Reverse range',
            Carbon::parse('2026-01-01 00:00:00 UTC'),
        );
    }

    public function test_all_bounded_overlap_shapes_are_rejected(): void
    {
        $cases = [
            ['2026-01-01', '2026-07-01', '2026-06-15', '2026-08-01'],
            ['2026-01-01', '2026-07-01', '2026-02-01', '2026-03-01'],
            ['2026-02-01', '2026-03-01', '2026-01-01', '2026-07-01'],
            ['2026-01-01', '2026-07-01', '2025-12-01', '2026-01-02'],
        ];

        foreach ($cases as $index => [$existingFrom, $existingUntil, $newFrom, $newUntil]) {
            $business = $this->business('bounded-overlap-'.$index);
            $this->createContract($business, $existingFrom, $existingUntil);

            try {
                $this->createContract($business, $newFrom, $newUntil);
                $this->fail('Overlapping bounded contract should have been rejected.');
            } catch (LogicException $exception) {
                $this->assertStringContainsString('BILLING_CONTRACT_OVERLAP', $exception->getMessage());
            }
        }
    }

    public function test_overlap_with_open_ended_contract_is_rejected(): void
    {
        $business = $this->business('open-overlap');
        $this->createContract($business, '2026-01-01');

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('BILLING_CONTRACT_OVERLAP');
        $this->createContract($business, '2026-07-01');
    }

    public function test_adjacent_periods_are_allowed(): void
    {
        $business = $this->business('adjacent');
        $first = $this->createContract($business, '2026-01-01', '2026-07-01');
        $second = $this->contracts()->create(
            $business->id,
            BusinessBillingContract::MODEL_MONTHLY_SUBSCRIPTION,
            Carbon::parse('2026-07-01 00:00:00 UTC'),
            'Adjacent monthly period',
        );

        $this->assertTrue($first->effective_until->equalTo($second->effective_from));
        $this->assertSame(2, BusinessBillingContract::withoutGlobalScopes()->where('business_id', $business->id)->count());
    }

    public function test_resolver_selects_historical_pay_per_order_and_later_monthly_contracts(): void
    {
        $business = $this->business('historical');
        $ppo = $this->createContract($business, '2026-01-01', '2026-07-01');
        $monthly = $this->contracts()->create(
            $business->id,
            BusinessBillingContract::MODEL_MONTHLY_SUBSCRIPTION,
            Carbon::parse('2026-07-01 00:00:00 UTC'),
            'Monthly cutover',
        );

        $this->assertSame($ppo->id, $this->resolver()->resolveForBusinessAt($business->id, Carbon::parse('2026-06-20 00:00:00 UTC'))?->id);
        $this->assertSame($monthly->id, $this->resolver()->resolveForBusinessAt($business->id, Carbon::parse('2026-08-20 00:00:00 UTC'))?->id);
    }

    public function test_resolver_uses_exclusive_end_boundary(): void
    {
        $business = $this->business('boundary');
        $this->createContract($business, '2026-01-01', '2026-07-01');
        $monthly = $this->contracts()->create(
            $business->id,
            BusinessBillingContract::MODEL_MONTHLY_SUBSCRIPTION,
            Carbon::parse('2026-07-01 00:00:00 UTC'),
            'Boundary contract',
        );

        $resolved = $this->resolver()->resolveForBusinessAt($business->id, Carbon::parse('2026-07-01 00:00:00 UTC'));
        $this->assertSame($monthly->id, $resolved?->id);
        $this->assertSame(BusinessBillingContract::MODEL_MONTHLY_SUBSCRIPTION, $resolved?->billing_model);
    }

    public function test_resolver_returns_null_when_no_contract_exists(): void
    {
        $business = $this->business('no-fallback');

        $this->assertNull($this->resolver()->resolveForBusinessAt($business->id, now()));
    }

    public function test_different_businesses_may_use_overlapping_clock_ranges(): void
    {
        $businessA = $this->business('tenant-a');
        $businessB = $this->business('tenant-b');
        $contractA = $this->createContract($businessA, '2026-01-01', '2026-12-01');
        $contractB = $this->createContract($businessB, '2026-01-01', '2026-12-01');

        $this->assertNotSame($contractA->id, $contractB->id);
        $this->assertSame($businessA->id, $contractA->business_id);
        $this->assertSame($businessB->id, $contractB->business_id);
    }

    public function test_open_ended_contract_resolves_for_future_timestamp(): void
    {
        $business = $this->business('future');
        $contract = $this->createContract($business, '2026-01-01');

        $this->assertSame($contract->id, $this->resolver()->resolveForBusinessAt($business->id, Carbon::parse('2036-01-01 00:00:00 UTC'))?->id);
    }

    private function contracts(): BillingContractService
    {
        return app(BillingContractService::class);
    }

    private function resolver(): BillingContractResolver
    {
        return app(BillingContractResolver::class);
    }

    private function createContract(Business $business, string $from, ?string $until = null): BusinessBillingContract
    {
        return $this->contracts()->create(
            $business->id,
            BusinessBillingContract::MODEL_PAY_PER_ORDER,
            Carbon::parse($from.' 00:00:00 UTC'),
            'Contract fixture',
            $until ? Carbon::parse($until.' 00:00:00 UTC') : null,
        );
    }

    private function business(string $suffix): Business
    {
        return Business::create([
            'name' => 'Billing Contract '.$suffix.' '.uniqid(),
            'slug' => 'billing-contract-'.$suffix.'-'.uniqid(),
            'type' => 'restaurant',
            'phone' => '+923001234567',
            'currency' => 'PKR',
            'is_active' => true,
            'approval_status' => 'approved',
        ]);
    }
}
