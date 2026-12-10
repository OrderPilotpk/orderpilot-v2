<?php

namespace Tests\Feature\MonthlyPhase3\Entitlements;

use App\Models\Business;
use Illuminate\Support\Facades\DB;

/**
 * Builds one restaurant per commercial cohort and measures what GET /api/v1/auth/me costs for it: the number of SQL statements, the
 * statements by table, and the median wall time (docs/billing/AUTH_ME_ENTITLEMENT_COST.md). Shared by the SQLite budget test and the
 * PostgreSQL measurement so both read the same scenario.
 */
trait AuthMeCostScenarios
{
    use EntitlementFixtures;

    /** @return array<string, Business> cohort => restaurant, each with one owner member, frozen clock 2026-06-01 12:00 UTC */
    protected function authMeCohorts(): array
    {
        $payg = $this->restaurant('payg');
        $legacy = $this->restaurant('legacy');
        $active = $this->subscribed('active', ['ai_bot', 'order_placement', 'web_ordering', 'analytics', 'table_ordering', 'knowledge_faqs']);
        $expired = $this->subscribed('expired');

        return ['payg' => $payg, 'legacy_weekly' => $legacy, 'monthly_active' => $active, 'monthly_expired' => $expired];
    }

    /** @return array{queries: int, ms: float, by_table: array<string, int>, businesses: int, entitlements: int} */
    protected function measureAuthMe(Business $business, int $runs = 5): array
    {
        $user = $this->ownerOf($business);
        $call = fn () => $this->actingAs($user)->withHeader('X-Business-Id', $business->id)->getJson('/api/v1/auth/me');
        $call()->assertOk();                                                                  // warm-up: class loading, config and route caches

        $times = [];
        $queries = 0;
        $byTable = [];
        $entitlements = 0;
        for ($i = 0; $i < $runs; $i++) {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $start = hrtime(true);
            $response = $call()->assertOk();
            $times[] = (hrtime(true) - $start) / 1e6;
            $log = DB::getQueryLog();
            DB::disableQueryLog();
            $queries = count($log);
            $byTable = [];
            foreach ($log as $q) {
                preg_match('/(?:from|into|update)\s+"?([a-z_]+)"?/i', $q['query'], $m);
                $byTable[$m[1] ?? 'other'] = ($byTable[$m[1] ?? 'other'] ?? 0) + 1;
            }
            arsort($byTable);
            $entitlements = count($response->json('data.businesses.0.entitlements') ?? []);
        }
        sort($times);

        return ['queries' => $queries, 'ms' => round($times[intdiv(count($times), 2)], 2), 'by_table' => $byTable, 'businesses' => 1, 'entitlements' => $entitlements];
    }
}
