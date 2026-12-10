<?php

namespace Tests\Feature\MonthlyPhase1;

use App\Domain\CommercialBilling\Admin\PrepaidAdminReadService;
use App\Models\Business;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Closure checks of Phase 1: wallet monitoring follows the wallet (not the current model), the migrations refuse to roll back over
 * monthly data, and the rollback compatibility behaviour cannot bypass administrative or security restrictions over HTTP.
 */
class ClosureGuardsTest extends TestCase
{
    use MonthlyFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-12-09 12:00:00'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function wallet(Business $b, int $balance): void
    {
        DB::table('business_wallets')->insert(array_merge(['id' => (string) Str::uuid(), 'business_id' => $b->id, 'balance_minor' => $balance, 'reserved_minor' => 0, 'currency' => 'PKR',
            'created_at' => now(), 'updated_at' => now()], []));
    }

    public function test_a_wallet_stays_monitored_after_its_restaurant_leaves_payg(): void
    {
        $payg = $this->makeBusiness();
        $this->markPrepaid($payg);
        $left = $this->makeBusiness();
        $this->markPrepaid($left);
        $this->wallet($payg, 500);   // no ledger behind it: a mismatch
        $this->wallet($left, 700);   // same, but this restaurant is monthly now
        $this->addHistory($left, 1, 'monthly_subscription', now()->subDay());

        $ids = app(PrepaidAdminReadService::class)->mismatchedBusinessIds();

        $this->assertEqualsCanonicalizing([$payg->id, $left->id], $ids, 'both wallets are checked; the model change must not hide one');
    }

    public function test_a_weekly_restaurant_with_a_wallet_record_is_monitored_too(): void
    {
        $weekly = $this->makeBusiness();
        $this->wallet($weekly, 900);

        $this->assertSame([$weekly->id], app(PrepaidAdminReadService::class)->mismatchedBusinessIds());
    }

    public function test_the_migrations_refuse_to_roll_back_over_monthly_records(): void
    {
        $b = $this->makeBusiness();
        $this->addHistory($b, 1, 'monthly_subscription', now()->subDay());
        $history = require database_path('migrations/2026_12_09_000001_create_business_commercial_models_table.php');
        $pin = require database_path('migrations/2026_12_09_000002_add_commercial_model_to_restaurant_orders.php');

        try {
            $history->down();
            $this->fail('the history rollback must be refused');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('Refusing to roll back', $e->getMessage());
        }
        $this->assertSame(1, DB::table('business_commercial_models')->count(), 'nothing was dropped');

        $this->makeOrder($b);
        try {
            $pin->down();
            $this->fail('the pin rollback must be refused');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('Refusing to roll back', $e->getMessage());
        }
        $this->assertTrue(\Illuminate\Support\Facades\Schema::hasColumn('restaurant_orders', 'commercial_model'));
    }

    /**
     * Over HTTP, an expired-trial monthly restaurant is reachable only as far as an approved, active one: a suspended or unapproved
     * restaurant gets exactly the refusal that an equally suspended PAYG restaurant gets.
     */
    public function test_compatibility_never_bypasses_suspension_or_approval_over_http(): void
    {
        $make = function (string $slug, array $state, bool $monthly) {
            $b = Business::create(array_merge(['name' => $slug, 'slug' => $slug, 'type' => 'restaurant', 'phone' => '+923001234567', 'currency' => 'PKR', 'timezone' => 'UTC',
                'is_active' => true, 'approval_status' => 'approved', 'trial_started_at' => now()->subDays(40), 'trial_ends_at' => now()->subDays(26)], $state));
            $monthly ? $this->addHistory($b, 1, 'monthly_subscription', now()->subDays(10)) : $this->markPrepaid($b);

            return $b;
        };
        $make('open-monthly', [], true);
        $make('open-payg', [], false);
        $make('susp-monthly', ['is_active' => false], true);
        $make('susp-payg', ['is_active' => false], false);
        $make('pend-monthly', ['approval_status' => 'pending'], true);
        $make('pend-payg', ['approval_status' => 'pending'], false);

        $status = fn (string $slug) => $this->getJson("/api/v1/storefront/{$slug}/menu")->status();

        $this->assertSame($status('open-payg'), $status('open-monthly'), 'an open monthly restaurant is treated like an open PAYG one');
        $this->assertSame($status('susp-payg'), $status('susp-monthly'), 'suspension gives monthly exactly the PAYG refusal');
        $this->assertSame($status('pend-payg'), $status('pend-monthly'), 'a pending approval gives monthly exactly the PAYG refusal');
        $this->assertSame(200, $status('open-monthly'));
        $this->assertNotSame(200, $status('susp-monthly'), 'a suspended restaurant is never served by the compatibility behaviour');
    }
}
