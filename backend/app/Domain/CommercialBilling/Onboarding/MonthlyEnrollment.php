<?php

namespace App\Domain\CommercialBilling\Onboarding;

use App\Models\Business;
use App\Models\BusinessSubscription;
use App\Models\SubscriptionPlanVersion;
use Carbon\CarbonImmutable;

/**
 * The one thing monthly approval needs from the subscription domain: start the restaurant's subscription on a plan version, inside the
 * approval transaction. The production binding forwards to Subscriptions\MonthlyEnrollmentService::enroll (workstream P4a); tests bind a
 * small double. Implementations must not open their own competing transaction semantics: they run inside the caller's transaction and
 * must throw (never swallow) on failure so the approval rolls back as a whole.
 */
interface MonthlyEnrollment
{
    public function enroll(Business $business, SubscriptionPlanVersion $version, string $actorId, string $reason, string $source, ?CarbonImmutable $now = null): BusinessSubscription;
}
