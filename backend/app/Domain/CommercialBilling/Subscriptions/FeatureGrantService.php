<?php

namespace App\Domain\CommercialBilling\Subscriptions;

use App\Domain\CommercialBilling\BillingModeService;
use App\Domain\CommercialBilling\CommercialAuditService;
use App\Domain\CommercialBilling\Entitlements\FeatureCatalog;
use App\Models\Business;
use App\Models\BusinessFeatureGrant;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Complimentary feature grants (spec §7.5). A grant is a row with a required reason and expiry; it only ever adds an entitlement when the
 * resolver finds the account operational and the subscription entitled, the feature implemented, plan-selectable and not opt-in, and every
 * dependency entitled. This service only validates what may be stored; the resolver re-checks everything at read time, so a grant can
 * never outlive its expiry, its revocation or a suspension.
 */
class FeatureGrantService
{
    public function __construct(private readonly CommercialAuditService $audit, private readonly BillingModeService $modes) {}

    public function grant(Business $business, string $featureKey, string $reason, CarbonImmutable $expiresAt, string $actorId, ?CarbonImmutable $now = null): BusinessFeatureGrant
    {
        $now ??= CarbonImmutable::now();
        if (trim($reason) === '') {
            throw new SubscriptionException('REASON_REQUIRED', 'A reason is required.', 422);
        }
        if ($expiresAt->lessThanOrEqualTo($now)) {
            throw new SubscriptionException('GRANT_EXPIRY_INVALID', 'A grant must expire in the future.', 422);
        }
        if (! FeatureCatalog::known($featureKey) || ! FeatureCatalog::isImplemented($featureKey)) {
            throw new SubscriptionException('FEATURE_NOT_GRANTABLE', 'This feature is unknown or not available, so it cannot be granted.', 422);
        }
        if (FeatureCatalog::featureClass($featureKey) === FeatureCatalog::CLASS_OPT_IN || ! FeatureCatalog::isPlanSelectable($featureKey)) {
            throw new SubscriptionException('FEATURE_NOT_GRANTABLE', 'Opt-in features and features that are not selectable in plans cannot be granted.', 422);
        }

        return DB::transaction(function () use ($business, $featureKey, $reason, $expiresAt, $actorId, $now): BusinessFeatureGrant {
            SubscriptionLocks::lockBusiness((string) $business->id);
            if (! $this->modes->isMonthly((string) $business->id)) {
                throw new SubscriptionException('SUBSCRIPTION_NOT_MONTHLY', 'Feature grants apply to monthly restaurants only.', 409);
            }
            $live = BusinessFeatureGrant::query()->where('business_id', $business->id)->where('feature_key', $featureKey)->whereNull('revoked_at')->where('expires_at', '>', $now)->exists();
            if ($live) {
                throw new SubscriptionException('GRANT_ALREADY_ACTIVE', 'This feature already has an active grant. Revoke it first.', 409);
            }
            $grant = BusinessFeatureGrant::query()->create([
                'business_id' => $business->id, 'feature_key' => $featureKey, 'reason' => mb_substr($reason, 0, 500), 'expires_at' => $expiresAt, 'granted_by_id' => $actorId,
            ]);
            $this->audit->record((string) $business->id, 'feature_grant.created', $grant, 'user', $actorId, $reason, null, null, ['feature_key' => $featureKey, 'expires_at' => $expiresAt->toIso8601String()]);

            return $grant;
        });
    }

    public function revoke(Business $business, string $grantId, string $reason, string $actorId, ?CarbonImmutable $now = null): BusinessFeatureGrant
    {
        $now ??= CarbonImmutable::now();
        if (trim($reason) === '') {
            throw new SubscriptionException('REASON_REQUIRED', 'A reason is required.', 422);
        }

        return DB::transaction(function () use ($business, $grantId, $reason, $actorId, $now): BusinessFeatureGrant {
            SubscriptionLocks::lockBusiness((string) $business->id);
            $grant = BusinessFeatureGrant::query()->where('business_id', $business->id)->whereKey($grantId)->lockForUpdate()->first();
            if ($grant === null) {
                throw new SubscriptionException('GRANT_NOT_FOUND', 'The grant does not exist.', 404);
            }
            if ($grant->revoked_at !== null) {
                return $grant;                                                          // idempotent
            }
            $grant->forceFill(['revoked_at' => $now, 'revoked_by_id' => $actorId, 'revoke_reason' => mb_substr($reason, 0, 500)])->save();
            $this->audit->record((string) $business->id, 'feature_grant.revoked', $grant, 'user', $actorId, $reason, null, ['feature_key' => $grant->feature_key], ['revoked_at' => $now->toIso8601String()]);

            return $grant;
        });
    }
}
