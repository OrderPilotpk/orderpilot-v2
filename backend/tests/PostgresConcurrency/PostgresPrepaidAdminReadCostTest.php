<?php

namespace Tests\PostgresConcurrency;

use App\Domain\CommercialBilling\Admin\PrepaidAdminReadService;
use App\Domain\CommercialBilling\BillingModeService;
use App\Domain\CommercialBilling\CommercialPricingVersionService;
use App\Domain\CommercialBilling\Payg\PaygPricingResolver;
use App\Domain\CommercialBilling\Wallet\WalletTopUpService;
use App\Models\Business;
use App\Models\User;
use App\Models\WalletTopUp;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Phase 9 query cost on real PostgreSQL. The number of SQL statements a SuperAdmin report issues must NOT grow with the number
 * of restaurants (no N+1): it is asserted for the overview, a full page of the list, and one restaurant's detail, with the same
 * bound at two cohort sizes. Timings are printed (not asserted: they depend on the machine).
 * Run through scripts/disposable-pg-test.sh (suite PostgresConcurrency, --filter PostgresPrepaidAdminReadCostTest).
 */
class PostgresPrepaidAdminReadCostTest extends TestCase
{
    private const CONFIG = ['commercial_billing.prepaid_enabled' => true, 'commercial_billing.payg_commission_v2' => true];

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        config(self::CONFIG);
        $this->admin = User::factory()->create(['is_superadmin' => true]);
    }

    public function test_statement_counts_do_not_grow_with_the_number_of_restaurants(): void
    {
        $service = app(PrepaidAdminReadService::class);
        $this->seedRestaurants(40);
        $small = $this->measure($service);
        $this->seedRestaurants(160);
        $large = $this->measure($service);

        fwrite(STDERR, "\n[cost] restaurants in cohort: ".$service->overview()['cohorts']['payg_total'].' '.json_encode(['small' => $small, 'large' => $large])."\n");
        foreach (['overview', 'list_page', 'detail'] as $report) {
            $this->assertSame($small[$report]['queries'], $large[$report]['queries'], "{$report}: statement count must not depend on the number of restaurants");
        }
        $this->assertLessThanOrEqual(30, $large['overview']['queries']);
        $this->assertLessThanOrEqual(3 * 25 + 15, $large['list_page']['queries'], 'at most three statements per row of the page plus the fixed ones');
        $this->assertLessThanOrEqual(3 * 50 + 15, $large['list_page_50']['queries']);
        $this->assertLessThanOrEqual(45, $large['detail']['queries']);
    }

    /** @return array<string, array{queries: int, ms: float}> */
    private function measure(PrepaidAdminReadService $service): array
    {
        // This test's own restaurants only: the suites share one database, so other restaurants must not change what is measured.
        $one = (string) Business::query()->where('name', 'like', 'CostBench %')->latest('created_at')->value('id');
        $run = function (\Closure $report): array {
            $queries = 0;
            DB::listen(function () use (&$queries) {
                $queries++;
            });
            $start = microtime(true);
            $report();

            return ['queries' => $queries, 'ms' => round((microtime(true) - $start) * 1000, 1)];
        };

        // Warm-up so container resolution and schema reads are not counted.
        $service->overview();

        return [
            'overview' => $run(fn () => $service->overview()),
            'list_page' => $run(fn () => $service->restaurants(['search' => 'CostBench', 'per_page' => 25, 'sort' => 'available', 'direction' => 'desc'])),
            // A full page: its cost is per ROW of the page (each row asks the canonical pricing resolver for its terms), not per restaurant in the cohort.
            'list_page_50' => $run(fn () => $service->restaurants(['search' => 'CostBench', 'per_page' => 50, 'sort' => 'available', 'direction' => 'desc'])),
            'detail' => $run(fn () => $service->detail(Business::withTrashed()->findOrFail($one))),
        ];
    }

    private function seedRestaurants(int $count): void
    {
        for ($i = 0; $i < $count; $i++) {
            $business = Business::create([
                'name' => 'CostBench '.($tag = Str::lower(Str::random(12))), 'slug' => 'costbench-'.$tag, 'type' => 'restaurant', 'phone' => '+923001234567',
                'currency' => 'PKR', 'timezone' => 'UTC', 'is_active' => true, 'approval_status' => 'approved',
            ]);
            $start = now()->subDays(40)->startOfSecond();
            app(BillingModeService::class)->assignToNewBusiness($business);
            app(CommercialPricingVersionService::class)->create($business->id, [
                'rate_basis_points' => 500, 'minimum_fee_minor' => null, 'maximum_fee_minor' => null, 'billable_sources' => ['whatsapp_ai'],
                'eligible_value_components' => ['items'], 'discount_treatment' => 'after_discount', 'currency' => 'PKR',
                'effective_from' => $start->copy()->addDays(14), 'pricing_source' => PaygPricingResolver::SOURCE_OVERRIDE,
            ]);
            $business->forceFill(['trial_started_at' => $start, 'trial_ends_at' => $start->copy()->addDays(14)])->save();
            $unique = Str::lower(Str::random(12));
            $topUp = WalletTopUp::withoutGlobalScopes()->create([
                'business_id' => $business->id, 'amount_minor' => 100_000, 'currency' => 'PKR', 'payment_method' => 'bank_transfer',
                'reference' => 'ref-'.$unique, 'reference_key' => 'bank_transfer:REF'.strtoupper($unique), 'status' => WalletTopUp::STATUS_PENDING,
                'idempotency_key' => 'cost-'.$unique, 'minimum_applied_minor' => 50_000, 'proof_disk' => 'local', 'proof_path' => 'proofs/'.$unique.'.png',
                'proof_mime_type' => 'image/png', 'proof_size_bytes' => 10, 'proof_sha256' => hash('sha256', $unique), 'proof_key' => hash('sha256', $unique),
                'submitted_at' => now(), 'submitted_by_type' => 'user', 'submitted_by_id' => (string) User::factory()->create()->id,
            ]);
            app(WalletTopUpService::class)->verify((string) $topUp->id, (string) $this->admin->id);
        }
    }
}
