<?php

namespace App\Domain\SubscriptionBilling;

use App\Domain\Billing\BillingContractResolver;
use App\Models\Business;
use App\Models\BusinessBillingContract;
use App\Models\BusinessMember;
use App\Models\BusinessSubscription;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use LogicException;

final class BusinessStaffSeatService
{
    public function __construct(
        private readonly BillingContractResolver $contracts,
    ) {}

    /**
     * Get authoritative maximum staff seat limit for the business.
     */
    public function getStaffLimit(Business $business, ?CarbonImmutable $at = null): int
    {
        $at ??= CarbonImmutable::now();
        $contract = $this->contracts->resolveForBusinessAt($business->id, $at);

        if ($contract?->billing_model === BusinessBillingContract::MODEL_MONTHLY_SUBSCRIPTION) {
            $monthlySub = $business->relationLoaded('monthlySubscriptions')
                ? $business->monthlySubscriptions->whereIn('status', BusinessSubscription::NON_TERMINAL_STATUSES)->sortByDesc('created_at')->first()
                : $business->monthlySubscriptions()
                    ->whereIn('status', BusinessSubscription::NON_TERMINAL_STATUSES)
                    ->with('planVersion')
                    ->orderByDesc('created_at')
                    ->first();

            if (! $monthlySub) {
                return 0;
            }

            $version = $monthlySub->relationLoaded('planVersion')
                ? $monthlySub->planVersion
                : $monthlySub->planVersion()->first();

            return (int) ($version?->staff_limit ?? 0);
        }

        // PPO / Legacy model fallback
        $activeSub = $business->relationLoaded('activeSubscription')
            ? $business->activeSubscription
            : $business->activeSubscription()->with('plan')->first();

        if ($activeSub && $activeSub->plan) {
            return (int) ($activeSub->plan->max_staff_users ?? 5);
        }

        $metaLimit = $business->metadata['max_staff_users'] ?? null;
        if ($metaLimit !== null && is_numeric($metaLimit)) {
            return (int) $metaLimit;
        }

        return 5;
    }

    /**
     * Count currently active staff members for the business.
     */
    public function getActiveStaffCount(Business $business): int
    {
        return (int) $business->members()->where('is_active', true)->count();
    }

    /**
     * Check whether a new staff member can be added / activated.
     */
    public function canAddStaffMember(Business $business, ?CarbonImmutable $at = null): bool
    {
        $limit = $this->getStaffLimit($business, $at);
        $current = $this->getActiveStaffCount($business);

        return $current < $limit;
    }

    /**
     * Assert that the business has available staff quota under transaction lock.
     */
    public function assertCanAddStaffMember(Business $business, ?CarbonImmutable $at = null): void
    {
        $limit = $this->getStaffLimit($business, $at);
        $current = $this->getActiveStaffCount($business);

        if ($current >= $limit) {
            throw new LogicException("STAFF_LIMIT_EXCEEDED: Business has reached its maximum staff seat limit of {$limit} (current active: {$current}).");
        }
    }

    /**
     * Add a member to the business with concurrency lock and quota enforcement.
     */
    public function addMember(
        Business $business,
        User $user,
        string $role = 'operator',
        bool $isActive = true,
        ?string $actorId = null
    ): BusinessMember {
        return DB::transaction(function () use ($business, $user, $role, $isActive): BusinessMember {
            // Lock business record for concurrency protection
            Business::query()->whereKey($business->id)->lockForUpdate()->firstOrFail();

            if ($isActive) {
                $this->assertCanAddStaffMember($business);
            }

            return BusinessMember::updateOrCreate(
                [
                    'business_id' => $business->id,
                    'user_id' => $user->id,
                ],
                [
                    'role' => $role,
                    'is_active' => $isActive,
                ]
            );
        });
    }

    /**
     * Activate an existing member with concurrency lock and quota enforcement.
     */
    public function activateMember(BusinessMember $member, ?string $actorId = null): BusinessMember
    {
        return DB::transaction(function () use ($member): BusinessMember {
            // Lock business record for concurrency protection
            $business = Business::query()->whereKey($member->business_id)->lockForUpdate()->firstOrFail();

            if (! $member->is_active) {
                $this->assertCanAddStaffMember($business);
                $member->update(['is_active' => true]);
            }

            return $member->fresh();
        });
    }
}
