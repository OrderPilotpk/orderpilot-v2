<?php

namespace Tests\PostgresConcurrency;

use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Tests\Feature\MonthlyPhase3\Entitlements\AuthMeCostScenarios;
use Tests\TestCase;

/**
 * GET /api/v1/auth/me on REAL PostgreSQL (disposable container only): the same cohorts and statement budgets as the SQLite test
 * (AuthMeQueryBudgetTest), plus the measured wall time that docs/billing/AUTH_ME_ENTITLEMENT_COST.md reports.
 */
class PostgresMonthlyAuthMeCostTest extends TestCase
{
    use AuthMeCostScenarios;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('pgsql', config('database.default'));
        $this->assertSame('orderpilot_concurrency_test', config('database.connections.pgsql.database'));
        $this->setGrace(72);
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_every_cohort_stays_within_its_statement_budget_on_postgresql(): void
    {
        foreach ($this->authMeCohorts() as $cohort => $business) {
            $m = $this->measureAuthMe($business);
            fwrite(STDERR, sprintf("\n[auth/me pgsql] %-16s %3d queries  %7.2f ms  %d entitlements  %s\n", $cohort, $m['queries'], $m['ms'], $m['entitlements'], json_encode($m['by_table'])));
            $this->assertLessThanOrEqual(\Tests\Feature\MonthlyPhase3\Entitlements\AuthMeQueryBudgetTest::BUDGET[$cohort], $m['queries'], "{$cohort} exceeded its /auth/me statement budget");
        }
    }
}
