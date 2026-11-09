import type { AccessStatus } from '../types';

/** Paid features that are enforced by the backend and shown here as visible-but-locked. */
export type PremiumFeature = 'analytics' | 'knowledge_faqs' | 'broadcast';

/**
 * Why a premium feature is locked (presentation only; the backend is the authority):
 * - not_entitled: the plan or a SuperAdmin override does not include it. Wallet funds would not change that.
 * - wallet_paused: the plan includes it, but an expired prepaid account has too little available verified funds.
 * - unknown: the entitlement or the access status could not be confirmed, so nothing is granted.
 * - unavailable: the feature has no working backend yet (Broadcast), whatever the plan says.
 */
export type PremiumLock = 'not_entitled' | 'wallet_paused' | 'unknown' | 'unavailable';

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

/** Returns null when the feature is available. */
export function premiumLockFor(
  feature: PremiumFeature,
  features: Record<string, boolean> | undefined,
  access: AccessStatus | null,
  isSuperAdmin = false,
): PremiumLock | null {
  // Broadcast has no working backend: it is never presented as usable.
  if (feature === 'broadcast') return 'unavailable';
  // The backend lets a SuperAdmin through; the screen follows.
  if (isSuperAdmin) return null;

  const flag = features?.[feature];
  if (flag === undefined) return 'unknown';
  if (flag === false) return 'not_entitled';

  // Entitled. Without a reported access status nothing is granted.
  if (!access) return 'unknown';
  if (access.billing_mode === 'prepaid' && access.trial_state === 'expired' && access.wallet_state !== 'sufficient') return 'wallet_paused';
  return null;
}
