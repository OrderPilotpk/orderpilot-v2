<?php

namespace App\Domain\CommercialBilling\Onboarding;

use App\Domain\CommercialBilling\Subscriptions\MonthlyEnrollmentService;
use App\Models\Business;
use App\Models\BusinessSubscription;
use App\Models\SubscriptionPlanVersion;
use Carbon\CarbonImmutable;

/** Production binding of MonthlyEnrollment: forwards to the P4a enrollment service with its exact signature. */
final class ServiceMonthlyEnrollment implements MonthlyEnrollment
{
    public function enroll(Business $business, SubscriptionPlanVersion $version, string $actorId, string $reason, string $source, ?CarbonImmutable $now = null): BusinessSubscription
    {
        if (! class_exists(MonthlyEnrollmentService::class)) {
            // Not merged into this build yet: refuse loudly instead of approving a restaurant that has no subscription.
            throw new OnboardingException('MONTHLY_ENROLLMENT_UNAVAILABLE', 'Monthly enrollment is not available in this build. Nothing was changed.', 503);
        }

        return app(MonthlyEnrollmentService::class)->enroll($business, $version, $actorId, $reason, $source, $now);
    }
}
