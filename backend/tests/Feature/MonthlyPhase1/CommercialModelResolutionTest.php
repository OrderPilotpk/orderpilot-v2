<?php

namespace Tests\Feature\MonthlyPhase1;

use App\Domain\CommercialBilling\BillingModeService;
use App\Domain\CommercialBilling\CommercialAccountingException;
use App\Domain\CommercialBilling\CommercialModelScope;
use App\Domain\CommercialBilling\CommercialModelUnresolvableException;
use App\Models\Business;
use App\Models\BusinessCommercialModel;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** The single answer to "which commercial model is this restaurant on?" and its SQL twin. */
class CommercialModelResolutionTest extends TestCase
{
    use MonthlyFixtures, RefreshDatabase;

    private BillingModeService $modes;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-12-09 12:00:00'));
        $this->modes = app(BillingModeService::class);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_with_no_history_the_answer_is_exactly_the_old_one(): void
    {
        $weekly = $this->makeBusiness();
        $payg = $this->makeBusiness();
        $this->markPrepaid($payg);

        $this->assertSame('legacy_weekly', $this->modes->modelFor($weekly->id));
        $this->assertSame('payg', $this->modes->modelFor($payg->id));
        $this->assertFalse($this->modes->isPrepaid($weekly->id));
        $this->assertTrue($this->modes->isLegacyWeekly($weekly->id));
        $this->assertTrue($this->modes->isPrepaid($payg->id));
        $this->assertFalse($this->modes->isMonthly($payg->id));
        $this->assertSame('prepaid_payg', $this->modes->modeFor($payg->id));
        $this->assertSame('legacy_weekly', $this->modes->modeFor($weekly->id));
    }

    public function test_a_prepaid_row_counts_now_whatever_its_effective_date_as_before_but_history_respects_the_date(): void
    {
        $future = $this->makeBusiness();
        $this->markPrepaid($future, now()->addDays(3));

        // The old isPrepaid() ignored effective_from, so "now" must too.
        $this->assertTrue($this->modes->isPrepaid($future->id));
        $this->assertSame('payg', $this->modes->modelFor($future->id));
        // A past instant before the row's effective date was weekly; from that date on it is PAYG.
        $this->assertSame('legacy_weekly', $this->modes->modelFor($future->id, now()->addDay()));
        $this->assertSame('payg', $this->modes->modelFor($future->id, now()->addDays(3)));
        $this->assertSame('payg', $this->modes->modelFor($future->id, now()->addDays(4)));
    }

    public function test_the_latest_effective_history_row_decides_and_a_future_row_is_ignored_until_its_time(): void
    {
        $b = $this->makeBusiness();
        $this->markPrepaid($b, now()->subDays(60));
        $this->addHistory($b, 1, 'monthly_subscription', now()->subDays(20));
        $this->addHistory($b, 2, 'payg', now()->subDays(5));
        $this->addHistory($b, 3, 'monthly_subscription', now()->addDays(2));

        $this->assertSame('payg', $this->modes->modelFor($b->id));
        $this->assertSame('monthly_subscription', $this->modes->modelFor($b->id, now()->subDays(10)));
        $this->assertSame('payg', $this->modes->modelFor($b->id, now()->subDays(25)), 'before the first history row the prepaid row decides');
        $this->assertSame('legacy_weekly', $this->modes->modelFor($b->id, now()->subDays(90)));
        $this->assertSame('monthly_subscription', $this->modes->modelFor($b->id, now()->addDays(2)));
        $this->assertTrue($this->modes->isPrepaid($b->id));
        $this->assertFalse($this->modes->isMonthly($b->id));
    }

    public function test_a_monthly_restaurant_is_neither_prepaid_nor_legacy_weekly(): void
    {
        $b = $this->makeBusiness();
        $this->addHistory($b, 1, 'monthly_subscription', now()->subDay());

        $this->assertTrue($this->modes->isMonthly($b->id));
        $this->assertFalse($this->modes->isPrepaid($b->id));
        $this->assertFalse($this->modes->isLegacyWeekly($b->id));
        $this->assertSame('monthly_subscription', $this->modes->modeFor($b->id));
        $this->expectException(CommercialAccountingException::class);
        $this->modes->assertLegacyBilling($b->id, 'X', 'weekly only');
    }

    public function test_unknown_history_data_never_becomes_a_charging_model(): void
    {
        $b = $this->makeBusiness();
        $this->markPrepaid($b);
        $this->addCorruptHistory($b, 1, 'something_else', now()->subDay());

        $this->assertNull($this->modes->modelOrNull($b->id));
        $this->assertFalse($this->modes->isPrepaid($b->id));
        $this->assertFalse($this->modes->isMonthly($b->id));
        $this->assertFalse($this->modes->isLegacyWeekly($b->id));
        $this->assertSame('unresolved', $this->modes->modeLabel(null));
        $this->expectException(CommercialModelUnresolvableException::class);
        $this->modes->modelFor($b->id);
    }

    public function test_the_history_is_append_only_and_validated(): void
    {
        $b = $this->makeBusiness();
        $row = $this->addHistory($b, 1, 'payg', now()->subDay());

        try {
            $row->update(['model' => 'monthly_subscription']);
            $this->fail('an update must be refused');
        } catch (CommercialAccountingException $e) {
            $this->assertStringContainsString('COMMERCIAL_MODEL_HISTORY_IMMUTABLE', $e->getMessage());
        }
        try {
            $row->delete();
            $this->fail('a delete must be refused');
        } catch (CommercialAccountingException $e) {
            $this->assertStringContainsString('COMMERCIAL_MODEL_HISTORY_IMMUTABLE', $e->getMessage());
        }
        try {
            $this->addHistory($b, 2, 'bogus', now());
            $this->fail('an unknown model must be refused');
        } catch (CommercialAccountingException $e) {
            $this->assertStringContainsString('COMMERCIAL_MODEL_INVALID', $e->getMessage());
        }
    }

    public function test_a_monthly_restaurant_cannot_be_switched_to_prepaid_by_the_old_path(): void
    {
        config(['commercial_billing.prepaid_enabled' => true]);
        $admin = \App\Models\User::factory()->create(['is_superadmin' => true]);
        $b = $this->makeBusiness();
        $this->addHistory($b, 1, 'monthly_subscription', now()->subDay());

        try {
            $this->modes->switchToPrepaid($b->id, (string) $admin->id, 'test', BillingModeService::PRICING_PAYG_TERMS);
            $this->fail('must be refused');
        } catch (CommercialAccountingException $e) {
            $this->assertStringContainsString('COMMERCIAL_MODEL_UNSUPPORTED_SOURCE', $e->getMessage());
        }
        $this->assertSame(0, DB::table('business_billing_modes')->where('business_id', $b->id)->count());
    }

    /** The shared SQL scope and the single-restaurant resolver must never disagree. */
    public function test_the_scope_and_the_resolver_give_identical_answers_for_every_history_shape(): void
    {
        $shapes = [];
        $shapes['none'] = $this->makeBusiness();
        $shapes['prepaid'] = $this->makeBusiness();
        $this->markPrepaid($shapes['prepaid']);
        $shapes['prepaid_future_date'] = $this->makeBusiness();
        $this->markPrepaid($shapes['prepaid_future_date'], now()->addDays(2));
        $shapes['monthly'] = $this->makeBusiness();
        $this->addHistory($shapes['monthly'], 1, 'monthly_subscription', now()->subDays(3));
        $shapes['prepaid_then_monthly'] = $this->makeBusiness();
        $this->markPrepaid($shapes['prepaid_then_monthly']);
        $this->addHistory($shapes['prepaid_then_monthly'], 1, 'monthly_subscription', now()->subDays(3));
        $shapes['monthly_then_payg'] = $this->makeBusiness();
        $this->markPrepaid($shapes['monthly_then_payg']);
        $this->addHistory($shapes['monthly_then_payg'], 1, 'monthly_subscription', now()->subDays(9));
        $this->addHistory($shapes['monthly_then_payg'], 2, 'payg', now()->subDays(3));
        $shapes['future_monthly_only'] = $this->makeBusiness();
        $this->addHistory($shapes['future_monthly_only'], 1, 'monthly_subscription', now()->addDays(3));
        $shapes['future_monthly_over_prepaid'] = $this->makeBusiness();
        $this->markPrepaid($shapes['future_monthly_over_prepaid']);
        $this->addHistory($shapes['future_monthly_over_prepaid'], 1, 'monthly_subscription', now()->addDays(3));
        $shapes['explicit_weekly'] = $this->makeBusiness();
        $this->markPrepaid($shapes['explicit_weekly']);
        $this->addHistory($shapes['explicit_weekly'], 1, 'legacy_weekly', now()->subDay());
        $shapes['corrupt'] = $this->makeBusiness();
        $this->markPrepaid($shapes['corrupt']);
        $this->addCorruptHistory($shapes['corrupt'], 1, 'bogus', now()->subDay());
        $shapes['effective_now_exactly'] = $this->makeBusiness();
        $this->addHistory($shapes['effective_now_exactly'], 1, 'monthly_subscription', now());

        $all = collect($shapes)->map(fn (Business $b) => $b->id)->values();
        foreach (BusinessCommercialModel::MODELS as $model) {
            $fromScope = CommercialModelScope::whereModel(DB::table('businesses')->select('businesses.id')->whereIn('businesses.id', $all), 'businesses.id', $model)
                ->pluck('id')->sort()->values()->all();
            $fromResolver = $all->filter(fn (string $id) => $this->modes->modelOrNull($id) === $model)->sort()->values()->all();
            $this->assertSame($fromResolver, $fromScope, "scope and resolver disagree for {$model}");
        }
        // A corrupt restaurant is selected by no model at all.
        foreach (BusinessCommercialModel::MODELS as $model) {
            $this->assertNotContains($shapes['corrupt']->id, CommercialModelScope::whereModel(DB::table('businesses')->select('businesses.id'), 'businesses.id', $model)->pluck('id')->all());
        }
        // Every non-corrupt restaurant is in exactly one model.
        foreach ($shapes as $name => $b) {
            if ($name === 'corrupt') {
                continue;
            }
            $hits = collect(BusinessCommercialModel::MODELS)->filter(fn ($m) => CommercialModelScope::whereModel(DB::table('businesses')->select('businesses.id')->where('businesses.id', $b->id), 'businesses.id', $m)->exists());
            $this->assertCount(1, $hits, "{$name} must be in exactly one model");
        }
    }

    public function test_the_scope_also_works_on_an_eloquent_query(): void
    {
        $weekly = $this->makeBusiness();
        $payg = $this->makeBusiness();
        $this->markPrepaid($payg);

        $this->assertSame([$payg->id], CommercialModelScope::wherePayg(Business::query(), 'businesses.id')->pluck('id')->all());
        $this->assertSame([$weekly->id], CommercialModelScope::whereLegacyWeekly(Business::query(), 'businesses.id')->pluck('id')->all());
        $this->assertSame([], CommercialModelScope::whereMonthly(Business::query(), 'businesses.id')->pluck('id')->all());
    }
}
