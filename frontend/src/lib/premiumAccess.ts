import type { FeatureEntitlement } from '../types';

/** Features the dashboard can show as visible-but-locked. Knowledge and Analytics are core features of a prepaid restaurant. */
export type PremiumFeature =
  | 'analytics' | 'knowledge_faqs' | 'broadcast' | 'table_ordering' | 'website_customization'
  | 'whatsapp_gateway' | 'meta_cloud_api' | 'ai_bot' | 'order_placement' | 'menu_flyer_processing' | 'menu_image_import' | 'public_storefront' | 'web_ordering';

/** Modules a restaurant may simply not have been told about (older server, PAYG): never locked on silence; the server enforces them either way. */
const UNREPORTED_IS_OPEN: PremiumFeature[] = ['table_ordering', 'website_customization', 'whatsapp_gateway', 'meta_cloud_api', 'ai_bot', 'order_placement', 'menu_flyer_processing', 'public_storefront', 'web_ordering'];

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
  whatsapp_gateway: 'WhatsApp inbox',
  meta_cloud_api: 'WhatsApp connection',
  ai_bot: 'WhatsApp AI assistant',
  order_placement: 'WhatsApp AI ordering',
  menu_flyer_processing: 'Menu flyers',
  menu_image_import: 'Menu import from image',
  public_storefront: 'Public restaurant page',
  web_ordering: 'Online ordering',
};

/** What the feature gives the restaurant, shown on its locked screen (the plan prices and names come from the published plans). */
export const PREMIUM_FEATURE_BENEFITS: Partial<Record<PremiumFeature, string[]>> = {
  table_ordering: ['Guests scan a QR code at the table and order from their phone', 'Each table has its own printable QR code', 'Table orders reach the kitchen like every other order'],
  website_customization: ['Your colours and fonts on your public page', 'Banners that show your best dishes and offers', 'An announcement bar for opening hours or deals'],
  analytics: ['Sales and order reports', 'Customer and item insights'],
  whatsapp_gateway: ['One shared inbox for every customer chat', 'Your team can take over a chat and reply', 'Chat history stays with your restaurant'],
  meta_cloud_api: ['The official WhatsApp Business connection', 'Messages go out and come in from your own number'],
  ai_bot: ['The assistant answers customers on WhatsApp, day and night', 'It knows your menu, prices and opening hours'],
  order_placement: ['Customers place complete orders in a WhatsApp chat', 'Orders reach the kitchen like every other order'],
  menu_flyer_processing: ['Upload your menu flyers and send them to customers', 'No retyping: the menu stays the one source'],
  menu_image_import: ['Photograph a printed menu and AI reads the items and prices', 'You review and edit everything before it is added'],
  public_storefront: ['A public page with your menu that anyone can open', 'The base for online ordering, Table QR and your own look'],
  web_ordering: ['Customers order from your restaurant page, pickup or delivery', 'Orders arrive in the same dashboard'],
  knowledge_faqs: ['The assistant answers from your own documents and FAQs'],
};

/** Route path (without any /app prefix) of each premium feature, used to mark navigation entries. */
export const PREMIUM_FEATURE_BY_PATH: Record<string, PremiumFeature> = {
  '/analytics': 'analytics',
  '/knowledge': 'knowledge_faqs',
  '/broadcast': 'broadcast',
  '/tables': 'table_ordering',
  '/website': 'website_customization',
  '/inbox': 'whatsapp_gateway',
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
  // The commercial modules are never hidden because a restaurant has not been told yet: the server enforces them either way.
  if (flag === undefined) return UNREPORTED_IS_OPEN.includes(feature) ? null : 'unknown';
  return flag ? null : 'not_entitled';
}
