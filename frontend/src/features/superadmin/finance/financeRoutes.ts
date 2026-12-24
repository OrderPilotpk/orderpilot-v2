/**
 * SuperAdmin Finance navigation: ONE level of destinations (no tabs inside tabs). Everything is addressed by `?section=` so existing
 * links keep working; `resolveFinanceRedirect` maps every section/deep link of the previous layout onto the new destinations.
 */
export const FINANCE_SECTIONS = ['overview', 'restaurants', 'wallets', 'transactions', 'subscriptions', 'whatsapp', 'ai-costs', 'plans', 'settings', 'incidents'] as const;
export type FinanceSection = (typeof FINANCE_SECTIONS)[number];

export interface FinanceDestination { id: FinanceSection; label: string; hint: string }

/** The primary destinations, in the order an administrator works through them. */
export const PRIMARY_DESTINATIONS: FinanceDestination[] = [
  { id: 'overview', label: 'Overview', hint: 'Financial position and what needs attention' },
  { id: 'restaurants', label: 'Restaurants', hint: 'Every restaurant\'s trial, wallet and pricing' },
  { id: 'wallets', label: 'Wallets & Top-ups', hint: 'Review and verify wallet top-ups' },
  { id: 'transactions', label: 'Transactions & Audit', hint: 'Trace money movements and decisions' },
  { id: 'subscriptions', label: 'Subscription Payments', hint: 'Verify monthly plan payments, exceptions and refunds' },
  { id: 'whatsapp', label: 'WhatsApp Billing', hint: 'Observed messaging usage and recorded Meta billing owner' },
  { id: 'ai-costs', label: 'AI Costs', hint: 'OrderPilot provider expenses and customer-key usage' },
  { id: 'plans', label: 'Plans', hint: 'Monthly plans, pricing-card preview and versions' },
  { id: 'settings', label: 'Finance Settings', hint: 'Pricing, wallet funding, access and advanced policies' },
];

export const SECTION_TITLES: Record<FinanceSection, string> = {
  overview: 'Overview', restaurants: 'Restaurants', wallets: 'Wallets & Top-ups', transactions: 'Transactions & Audit', subscriptions: 'Subscription Payments', whatsapp: 'WhatsApp Billing',
  'ai-costs': 'AI Costs', plans: 'Plans', settings: 'Finance Settings', incidents: 'Finance incidents',
};

/** The destination highlighted in the navigation for a section (incident history belongs under Restaurants). */
export const navSectionFor = (section: FinanceSection): FinanceSection => (section === 'incidents' ? 'restaurants' : section);

/** Section ids of the profile page of one restaurant (anchors of the full-page profile). */
export type ProfileAnchor = 'position' | 'pricing' | 'activity' | 'whatsapp' | 'controls' | 'history';

export const restaurantProfilePath = (businessId: string, anchor?: ProfileAnchor): string => `/admin/finance/restaurants/${encodeURIComponent(businessId)}${anchor ? `#${anchor}` : ''}`;

const isSection = (value: string | null): value is FinanceSection => !!value && (FINANCE_SECTIONS as readonly string[]).includes(value);

/** Where a deep link of the previous layout (detail_tab / pa) lands on the restaurant profile. */
function legacyAnchor(detailTab: string | null, pa: string | null): ProfileAnchor | undefined {
  if (pa === 'whatsapp') return 'whatsapp';
  if (pa === 'history' || pa === 'contribution') return 'history';
  switch (detailTab) {
    case 'settings': return 'controls';
    case 'orders': case 'bills': case 'payments': case 'wallet': return 'activity';
    case 'payg': return pa === 'access' || pa === 'features' ? 'controls' : 'position';
    default: return undefined;
  }
}

/**
 * Where a URL of the previous Finance layout (`?section=payments`, `?section=payg&payg=restaurants`, `?section=restaurants&business_id=…&detail_tab=…`)
 * now lives. Returns null when the URL already addresses a current destination. Parameters that still mean something
 * (business_id, period/start/end, pcohort, search…) are carried over; section-internal ones are renamed.
 */
export function resolveFinanceRedirect(params: URLSearchParams): string | null {
  const raw = params.get('section');
  // Weekly billing has been retired: its old destinations land on the Overview.
  if (raw === 'legacy' || raw === 'payments') return '/admin/finance';
  if (isSection(raw)) {
    // A restaurant deep link of the old drawer now opens the full-page profile.
    if (raw === 'restaurants' && params.get('business_id') && params.get('detail_tab')) {
      return restaurantProfilePath(params.get('business_id')!, legacyAnchor(params.get('detail_tab'), params.get('pa')));
    }
    return null;
  }
  const carry = (drop: string[] = []) => {
    const out = new URLSearchParams(params);
    ['section', 'payg', 'detail_tab', 'pa', ...drop].forEach((key) => out.delete(key));
    return out;
  };
  const to = (section: FinanceSection, extra: Record<string, string> = {}, drop: string[] = []) => {
    const out = carry(drop);
    out.set('section', section);
    Object.entries(extra).forEach(([key, value]) => out.set(key, value));
    return `/admin/finance?${out.toString()}`;
  };
  const businessId = params.get('business_id');
  switch (raw) {
    case 'wallet-topups': return to('wallets');
    case 'costs': return to('ai-costs');
    case 'setup': return to('settings');
    case 'payg': {
      const view = params.get('payg');
      if (view === 'restaurants') return businessId ? restaurantProfilePath(businessId, legacyAnchor('payg', params.get('pa'))) : to('restaurants');
      if (view === 'incidents') return to('incidents');
      if (view === 'whatsapp') return to('whatsapp');
      if (view === 'pricing') return to('settings', { s: 'pricing' });
      return to('overview');
    }
    default: return null;
  }
}
