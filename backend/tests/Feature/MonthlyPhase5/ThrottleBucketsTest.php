<?php

namespace Tests\Feature\MonthlyPhase5;

use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * Laravel keys an unnamed numeric throttle (`throttle:N,M`) by the signed-in user only, so every such route shared ONE counter per
 * user: a burst on one billing screen could lock the same user out of unrelated billing actions (and the limits N differed per route).
 * Every billing route now passes a third argument (a bucket name), which gives it its own counter.
 */
class ThrottleBucketsTest extends TestCase
{
    public function test_every_billing_route_with_a_numeric_throttle_has_its_own_named_bucket(): void
    {
        $shared = [];
        $buckets = [];
        foreach (Route::getRoutes() as $route) {
            $uri = $route->uri();
            if (! preg_match('#(superadmin|subscription|billing|wallet|payments?|invoices?|transitions?|onboarding|commission)#', $uri)) {
                continue;
            }
            foreach ($route->gatherMiddleware() as $middleware) {
                if (is_string($middleware) && preg_match('/^throttle:(\d+),(\d+)(?:,(.+))?$/', $middleware, $m)) {
                    if (($m[3] ?? '') === '') {
                        $shared[] = implode('|', $route->methods()).' '.$uri.' ['.$middleware.']';
                    } else {
                        $buckets[$m[3]][] = implode('|', $route->methods()).' '.$uri;
                    }
                }
            }
        }
        $this->assertSame([], $shared, "Routes sharing the per-user numeric bucket:\n".implode("\n", $shared));
        $this->assertNotEmpty($buckets);
    }
}
