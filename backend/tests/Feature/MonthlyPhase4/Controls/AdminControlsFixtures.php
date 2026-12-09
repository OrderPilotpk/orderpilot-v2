<?php

namespace Tests\Feature\MonthlyPhase4\Controls;

use App\Domain\CommercialBilling\Subscriptions\Admin\PendingTransitionGuard;
use App\Models\Business;
use App\Models\BusinessMember;
use App\Models\BusinessSubscription;
use App\Models\SubscriptionPlanVersion;
use App\Models\User;
use Carbon\CarbonImmutable;
use Tests\Feature\MonthlyPhase3\Lifecycle\LifecycleFixtures;

/** Builders for the SuperAdmin subscription controls tests (frozen clock 2026-06-01 12:00 UTC, servicing on, grace 72h). */
trait AdminControlsFixtures
{
    use LifecycleFixtures;

    protected const BASE = '/api/v1/superadmin/subscription-billing/businesses';

    protected function bootControls(): void
    {
        $this->travelTo($this->at('2026-06-01 12:00:00'));
        $this->setGrace(72);
        config(['commercial_billing.monthly.servicing_enabled' => true]);
    }

    protected function url(Business|string $business, string $path = ''): string
    {
        $id = $business instanceof Business ? $business->id : $business;

        return self::BASE.'/'.$id.'/subscription'.($path === '' ? '' : '/'.$path);
    }

    /** A covered monthly subscription (1 complimentary month) ready to be controlled. */
    protected function coveredSubscription(?SubscriptionPlanVersion $version = null, ?Business $business = null): BusinessSubscription
    {
        $business ??= $this->monthlyBusiness();
        $subscription = $this->startSubscription($business, $version ?? $this->publishedVersion(), CarbonImmutable::now());
        app(\App\Domain\CommercialBilling\Subscriptions\SubscriptionService::class)->grantComplimentary($subscription->id, 1, 'fixture coverage', $this->actor(), null, CarbonImmutable::now());

        return $subscription->fresh();
    }

    protected function ownerOfBusiness(Business $business, string $role = 'owner'): User
    {
        $user = User::factory()->create();
        BusinessMember::create(['business_id' => $business->id, 'user_id' => $user->id, 'role' => $role, 'is_active' => true]);

        return $user;
    }

    protected function pendingTransitions(bool $pending = true): void
    {
        app()->instance(PendingTransitionGuard::class, new class($pending) implements PendingTransitionGuard {
            public function __construct(private readonly bool $pending) {}

            public function hasPending(string $businessId): bool
            {
                return $this->pending;
            }
        });
    }

    /** @return array<string, string> */
    protected function idem(string $key): array
    {
        return ['Idempotency-Key' => $key];
    }
}
