import type { FeatureEntitlement } from '../types';

/** Features the dashboard can show as visible-but-locked. Knowledge and Analytics are core features of a prepaid restaurant. */
export type PremiumFeature = 'analytics' | 'knowledge_faqs' | 'broadcast' | 'table_ordering' | 'website_customization';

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
  table_ordering: 'Table & QR',
  website_customization: 'Website',
};

/** What the feature gives the restaurant, shown on its locked screen (the plan prices and names come from the published plans). */
export const PREMIUM_FEATURE_BENEFITS: Partial<Record<PremiumFeature, string[]>> = {
  table_ordering: ['Guests scan a QR code at the table and order from their phone', 'Each table has its own printable QR code', 'Table orders reach the kitchen like every other order'],
  website_customization: ['Your colours and fonts on your public page', 'Banners that show your best dishes and offers', 'An announcement bar for opening hours or deals'],
  analytics: ['Sales and order reports', 'Customer and item insights'],
  knowledge_faqs: ['The assistant answers from your own documents and FAQs'],
};

/** Route path (without any /app prefix) of each premium feature, used to mark navigation entries. */
export const PREMIUM_FEATURE_BY_PATH: Record<string, PremiumFeature> = {
  '/analytics': 'analytics',
  '/knowledge': 'knowledge_faqs',
  '/broadcast': 'broadcast',
  '/tables': 'table_ordering',
  '/website': 'website_customization',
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
  // Table & QR and Website are never hidden because a restaurant has not been told yet: the server enforces them either way.
  if (flag === undefined) return feature === 'table_ordering' || feature === 'website_customization' ? null : 'unknown';
  return flag ? null : 'not_entitled';
}
