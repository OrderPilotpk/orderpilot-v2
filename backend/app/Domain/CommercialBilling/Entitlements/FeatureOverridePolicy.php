<?php

namespace App\Domain\CommercialBilling\Entitlements;

/**
 * Which keys a SuperAdmin may store in `businesses.metadata.feature_overrides` (spec §7.6). Before Phase 2 any string was accepted, so a
 * typo silently created a dead (or, once a gate existed, a harmful) override. Now a key must be a catalog feature that an override can
 * meaningfully affect, or one of the explicit technical keys below. The resolver is unchanged: an unknown stored key stays inert and is
 * never deleted automatically.
 */
final class FeatureOverridePolicy
{
    /** Technical switches read directly by the agent kernel; they are not plan features. */
    public const TECHNICAL_KEYS = ['ai_kernel', 'ai_efficient_model'];

    /** Reasons shorter than this are not a reason. */
    public const MIN_REASON_LENGTH = 3;

    /** A key that a new override may be written for. */
    public static function allowed(string $key): bool
    {
        if (in_array($key, self::TECHNICAL_KEYS, true)) {
            return true;
        }

        // Every catalog feature may carry a recorded override. For an unavailable feature it is inert: the resolver never enables it.
        return FeatureCatalog::known($key);
    }

    /** A key that is stored today but may no longer be written: an administrator may still CLEAR it. */
    public static function isStale(string $key): bool
    {
        return ! self::allowed($key);
    }

    /** @return list<string> every key a new override may be written for */
    public static function allowedKeys(): array
    {
        return array_values(array_unique(array_merge(FeatureCatalog::keys(), self::TECHNICAL_KEYS)));
    }
}
