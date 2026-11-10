/** Features the dashboard can show as visible-but-locked. Knowledge and Analytics are core features of a prepaid restaurant. */
export type PremiumFeature = 'analytics' | 'knowledge_faqs' | 'broadcast';

/**
 * Why a premium feature is locked (presentation only; the backend is the authority):
 * - not_entitled: Laravel reports the feature as off for this restaurant (a legacy plan without it, or a SuperAdmin switch-off).
 * - unknown: Laravel did not report the feature, so nothing is granted.
 * - unavailable: the feature has no working backend yet (Broadcast), whatever the plan says.
 * The wallet is deliberately not part of this: it only limits new paid WhatsApp AI orders, never these pages.
 */
export type PremiumLock = 'not_entitled' | 'unknown' | 'unavailable';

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
): PremiumLock | null {
  // Broadcast has no working backend: it is never presented as usable.
  if (feature === 'broadcast') return 'unavailable';
  // The backend lets a SuperAdmin through; the screen follows.
  if (isSuperAdmin) return null;

  const flag = features?.[feature];
  if (flag === undefined) return 'unknown';
  return flag ? null : 'not_entitled';
}
