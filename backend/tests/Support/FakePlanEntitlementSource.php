<?php

namespace Tests\Support;

use App\Domain\CommercialBilling\Entitlements\PlanEntitlementSource;
use App\Models\Business;

/**
 * Test double for the Phase 3 plan source: lets a test say "this monthly restaurant's plan includes exactly these features and limits".
 * Usage: FakePlanEntitlementSource::bind(['ai_bot', 'web_ordering'], ['ai_daily_runs' => 3]); (a restaurant must also be monthly:
 * use the Phase 1 fixture helper MonthlyFixtures::addHistory($business, 1, 'monthly_subscription', now()->subDay())).
 * Returning features = null keeps the compatibility behaviour.
 */
final class FakePlanEntitlementSource implements PlanEntitlementSource
{
    /** @param list<string>|null $features @param array<string, int> $limits */
    public function __construct(public ?array $features = [], public array $limits = []) {}

    public static function bind(?array $features, array $limits = []): self
    {
        $fake = new self($features, $limits);
        app()->instance(PlanEntitlementSource::class, $fake);
        // The resolver is a constructor-injected singleton in some paths: drop cached instances so the fake is seen.
        app()->forgetInstance(\App\Domain\CommercialBilling\Entitlements\EntitlementResolver::class);

        return $fake;
    }

    public function featuresFor(Business $business): ?array
    {
        return $this->features;
    }

    public function limitsFor(Business $business): array
    {
        return $this->limits;
    }
}
