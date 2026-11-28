import type { FeatureEntitlement } from '../types';

/** Features the dashboard can show as visible-but-locked. Knowledge and Analytics are core features of a prepaid restaurant. */
export type PremiumFeature = 'analytics' | 'knowledge_faqs' | 'broadcast';

/**
 * Why a premium feature is locked (presentation only; the backend is the authority):
 * - not_entitled: Laravel reports the feature as off for this restaurant (a legacy plan without it, or a SuperAdmin switch-off).
 * - unknown: Laravel did not report the feature, so nothing is granted.
 * - unavailable: the feature has no working backend yet (Broadcast), whatever the plan says.
 * - not_purchased / administratively_denied: the Phase 6 entitlement state Laravel reported (an add-on not bought; switched
 *   off by OrderPilot). When the entitlement is reported, it decides; the boolean flag is the fallback.
 * The wallet is deliberately not part of this: it only limits new paid WhatsApp AI orders, never these pages.
 */
export type PremiumLock = 'not_entitled' | 'not_purchased' | 'administratively_denied' | 'unknown' | 'unavailable';

export const PREMIUM_FEATURE_LABELS: Record<PremiumFeature, string> = {
  analytics: 'Analytics',
  knowledge_faqs: 'Knowledge',
  broadcast: 'Broadcast',
};

/** Route path (without any /app prefix) of each premium feature, used to mark navigation entries. */
export const PREMIUM_FEATURE_BY_PATH: Record<string, PremiumFeature> = {
  '/analytics': 'analytics',
  '/knowledge': 'knowledge_faqs',
  '/broadcast': 'broadcast',
};

/**
 * Returns null when the feature is available. The flags come from Laravel (/workspace and /auth/me), which applies the plan, the
 * prepaid core-feature rule and any explicit SuperAdmin switch-off in one place; this only presents that answer.
 */
export function premiumLockFor(
  feature: PremiumFeature,
  features: Record<string, boolean> | undefined,
  isSuperAdmin = false,
  entitlements?: Record<string, FeatureEntitlement>,
): PremiumLock | null {
  // Broadcast has no working backend: it is never presented as usable.
  if (feature === 'broadcast') return 'unavailable';
  // The backend lets a SuperAdmin through; the screen follows.
  if (isSuperAdmin) return null;

  const entitlement = entitlements?.[feature];
  if (entitlement && typeof entitlement.allowed === 'boolean') {
    if (entitlement.allowed) return null;
    if (entitlement.state === 'unavailable') return 'unavailable';
    if (entitlement.state === 'not_purchased') return 'not_purchased';
    if (entitlement.state === 'administratively_denied') return 'administratively_denied';
    return 'not_entitled';
  }

  const flag = features?.[feature];
  if (flag === undefined) return 'unknown';
  return flag ? null : 'not_entitled';
}
