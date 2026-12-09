<?php

namespace Tests\Feature\MonthlyPhase3\Entitlements;

use App\Domain\CommercialBilling\Entitlements\EntitlementResolver;
use App\Domain\CommercialBilling\Entitlements\PlanEntitlementSource;
use App\Domain\CommercialBilling\Subscriptions\SubscriptionPlanEntitlementSource;
use App\Domain\CommercialBilling\Subscriptions\SubscriptionService;
use App\Models\Business;
use App\Models\BusinessMember;
use App\Models\BusinessSubscription;
use App\Models\SubscriptionPlanVersion;
use App\Models\User;
use Carbon\CarbonImmutable;
use Tests\Feature\MonthlyPhase2\Enforcement\EnforcementFixtures;
use Tests\Feature\MonthlyPhase3\Lifecycle\LifecycleFixtures;

/**
 * A real monthly restaurant in a chosen subscription state (the real SubscriptionPlanEntitlementSource, no fake), on the frozen clock
 * 2026-06-01 12:00 UTC. Subscriptions are created through the service only.
 */
trait EntitlementFixtures
{
    use EnforcementFixtures, LifecycleFixtures;

    protected const NOW = '2026-06-01 12:00:00';

    protected ?SubscriptionPlanVersion $version = null;

    protected ?BusinessSubscription $subscription = null;

    protected function useRealPlanSource(): void
    {
        app()->instance(PlanEntitlementSource::class, app()->make(SubscriptionPlanEntitlementSource::class));
        app()->forgetInstance(EntitlementResolver::class);
    }

    /** @param list<string> $features @param array<string, int> $limits */
    protected function subscribed(string $state, array $features = ['ai_bot', 'order_placement', 'web_ordering', 'analytics', 'table_ordering'], array $limits = [], array $meta = []): Business
    {
        $this->travelTo($this->at(self::NOW));
        $business = $this->restaurant('monthly', null, 'Business', $meta);
        $this->useRealPlanSource();
        $this->version = $this->publishedVersion($features, $limits);
        $now = CarbonImmutable::now();
        $service = app(SubscriptionService::class);

        if ($state === 'trialing') {
            $business->forceFill(['trial_started_at' => $now->subDay(), 'trial_ends_at' => $now->addDays(7)])->save();
            $this->subscription = $service->start($business->fresh(), $this->version, $now);
        } elseif ($state === 'grace') {
            $this->subscription = $service->start($business, $this->version, $now);                       // no trial, no payment: grace from the start
        } elseif ($state === 'expired') {
            $this->subscription = $service->start($business, $this->version, $now->subDays(10));
        } else {
            $this->subscription = $service->start($business, $this->version, $now->subDays(1));
            $service->grantComplimentary($this->subscription->id, 1, 'fixture coverage', $this->actor(), null, $now->subDays(1));
            if ($state === 'cancelled') {
                $service->cancelImmediately($this->subscription->id, 'fixture cancellation', $this->actor(), null, $now);
            }
        }

        return $business->fresh();
    }

    protected function ownerOf(Business $business, string $role = 'owner'): User
    {
        $user = User::factory()->create();
        BusinessMember::create(['business_id' => $business->id, 'user_id' => $user->id, 'role' => $role, 'is_active' => true]);

        return $user;
    }
}
