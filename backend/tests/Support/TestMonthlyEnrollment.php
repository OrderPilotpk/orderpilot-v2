<?php

namespace Tests\Support;

use App\Domain\CommercialBilling\Onboarding\MonthlyEnrollment;
use App\Models\Business;
use App\Models\BusinessSubscription;
use App\Models\SubscriptionPlanVersion;
use Carbon\CarbonImmutable;

/**
 * Test-only decorator of the REAL MonthlyEnrollmentService (behind the MonthlyEnrollment seam): it records calls and can inject a failure,
 * otherwise it forwards to the real service (history row, subscription, audit). `failWith` makes it throw, to prove the approval rolls back.
 */
final class TestMonthlyEnrollment implements MonthlyEnrollment
{
    public static ?\Throwable $failWith = null;

    /** @var list<array{business: string, version: string, actor: string, reason: string, source: string}> */
    public static array $calls = [];

    public static function reset(): void
    {
        self::$failWith = null;
        self::$calls = [];
    }

    public function enroll(Business $business, SubscriptionPlanVersion $version, string $actorId, string $reason, string $source, ?CarbonImmutable $now = null): BusinessSubscription
    {
        self::$calls[] = ['business' => (string) $business->id, 'version' => (string) $version->id, 'actor' => $actorId, 'reason' => $reason, 'source' => $source];
        if (self::$failWith !== null) {
            throw self::$failWith;
        }

        return app(\App\Domain\CommercialBilling\Subscriptions\MonthlyEnrollmentService::class)->enroll($business, $version, $actorId, $reason, $source, $now);
    }
}
