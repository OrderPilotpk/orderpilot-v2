// @vitest-environment jsdom
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { cleanup, render, screen, waitFor } from '@testing-library/react';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { MemoryRouter, Route, Routes } from 'react-router-dom';
import { useWorkspaceStore } from '../store/workspace.store';
import { AppShell } from '../components/layout/AppShell';
import { Sidebar } from '../components/layout/Sidebar';
import { MobileBottomNav } from '../components/layout/MobileBottomNav';
import { PremiumLockedScreen } from '../components/shared/PremiumFeatureGuard';
import { resolvePageTitle } from '../components/layout/navConfig';
import { getVerticalConfig } from '../verticals/registry';
import { AiUsageIndicator } from '../features/billing/subscription/AiUsageIndicator';
import { subscriptionBillingApi, type OwnerSubscription, type OwnerSubscriptionOverview } from '../features/billing/subscription/subscriptionBillingApi';
import {
  aiUsageSummary, billingNavLabel, monthlyAiStatusLabel, monthlyBannerView, monthlyChipView, monthlyLockFor, MONTHLY_LOCK_COPY,
} from '../lib/monthlyShell';
import { aiStatusLabel } from '../features/settings/SettingsPage';

vi.mock('../features/billing/subscription/subscriptionBillingApi', async (importOriginal) => {
  const actual = await importOriginal<typeof import('../features/billing/subscription/subscriptionBillingApi')>();
  return { ...actual, subscriptionBillingApi: { ...actual.subscriptionBillingApi, getOverview: vi.fn(), getRecommendations: vi.fn().mockRejectedValue(new Error('offline')) } };
});
vi.mock('../hooks/useInbox', () => ({ useInbox: () => ({ conversations: [] }) }));
vi.mock('../components/layout/WhatsAppReconnectBanner', () => ({ WhatsAppReconnectBanner: () => null }));
vi.mock('../components/layout/MetaPaymentBanner', () => ({ MetaPaymentBanner: () => null }));
vi.mock('../features/alerts/OrderAlertCenter', () => ({ OrderAlertCenter: () => null }));
vi.mock('../hooks/useWhatsAppConnection', () => ({ useWhatsAppConnection: () => ({ connection: { status: 'connected', features: {} } }) }));
vi.mock('../hooks/useOrders', () => ({ useOrders: () => ({ orders: [] }) }));
vi.mock('../api/auth.api', async (importOriginal) => {
  const actual = await importOriginal<typeof import('../api/auth.api')>();
  return { ...actual, authApi: { ...actual.authApi, me: vi.fn(), logout: vi.fn() } };
});
const legacySubscription = vi.hoisted(() => ({ value: undefined as unknown }));
vi.mock('../hooks/useSubscription', () => ({ useSubscription: () => ({ subscription: legacySubscription.value }) }));

const TZ = 'Asia/Karachi';
const WALLET_WORDS = /wallet|commission|top-?up|add funds|funds/i;

function sub(partial: Partial<OwnerSubscription>): OwnerSubscription {
  return {
    id: 's1', state: 'active', started_at: '2026-11-01T00:00:00Z', trial_ends_at: '2026-11-15T00:00:00Z', covered_until: '2027-01-10T12:00:00Z', grace_ends_at: null,
    cancel_at_period_end: false, cancel_effective_at: null, plan: null, covering_period: null, scheduled_change: null,
    flags: { invoice_open: false, payment_pending: false, cancel_at_period_end: false, in_grace: false, access_inactive: false },
    ...partial,
  };
}
const overview = (s: OwnerSubscription | null, usage?: OwnerSubscriptionOverview['ai_usage']): OwnerSubscriptionOverview => ({
  billing_model: 'monthly_subscription', subscription: s, ai_usage: usage ?? null, servicing: { enabled: true },
});

describe('monthly banner copy per derived state', () => {
  it('trial: says what continues and links to billing, with the date in the business time zone', () => {
    const v = monthlyBannerView(sub({ state: 'trialing', trial_ends_at: '2026-12-31T20:00:00Z', covered_until: '2026-12-31T20:00:00Z' }), TZ)!;
    expect(v.key).toBe('trialing');
    expect(v.headline).toContain('1 Jan 2027');   // 20:00 UTC on 31 Dec is already 1 Jan in Karachi
    expect(v.tone).toBe('info');
  });

  it('active with no renewal invoice shows nothing; with one it announces the renewal', () => {
    expect(monthlyBannerView(sub({}), TZ)).toBeNull();
    const v = monthlyBannerView(sub({ flags: { invoice_open: true, payment_pending: false, cancel_at_period_end: false, in_grace: false, access_inactive: false } }), TZ)!;
    expect(v.key).toBe('renewal_due');
    expect(v.headline).toContain('10 Jan 2027');
  });

  it('a renewal whose payment is pending says it does not extend the plan yet', () => {
    const v = monthlyBannerView(sub({ flags: { invoice_open: true, payment_pending: true, cancel_at_period_end: false, in_grace: false, access_inactive: false } }), TZ)!;
    expect(v.detail).toContain('waiting to be verified');
  });

  it('cancel at period end, grace, expired and cancelled', () => {
    expect(monthlyBannerView(sub({ cancel_at_period_end: true, cancel_effective_at: '2027-01-10T12:00:00Z' }), TZ)!.key).toBe('cancel_at_period_end');
    const grace = monthlyBannerView(sub({ state: 'grace', grace_ends_at: '2027-01-14T12:00:00Z' }), TZ)!;
    expect(grace.key).toBe('grace');
    expect(grace.headline).toContain('14 Jan 2027');
    const expired = monthlyBannerView(sub({ state: 'expired' }), TZ)!;
    expect(expired.tone).toBe('danger');
    expect(expired.headline).toContain('New orders and the AI assistant are stopped');
    for (const word of ['sign in', 'billing and payment', 'inbox', 'existing orders', 'public menu']) expect(expired.detail).toContain(word);
    const cancelled = monthlyBannerView(sub({ state: 'cancelled' }), TZ)!;
    expect(cancelled.key).toBe('cancelled');
    expect(cancelled.detail).toContain('public menu');
  });

  it('never uses wallet, commission or top-up wording, nor the legacy plan wording, in any state', () => {
    const states: Partial<OwnerSubscription>[] = [{ state: 'trialing' }, {}, { state: 'grace', grace_ends_at: '2027-01-14T12:00:00Z' }, { state: 'expired' }, { state: 'cancelled' }, { cancel_at_period_end: true }];
    for (const s of states) {
      const v = monthlyBannerView(sub({ ...s, flags: { invoice_open: true, payment_pending: false, cancel_at_period_end: false, in_grace: false, access_inactive: false } }), TZ);
      const chip = monthlyChipView(sub(s), TZ);
      for (const text of [v?.headline, v?.detail, v?.cta, chip?.text, chip?.label]) {
        if (text) { expect(text).not.toMatch(WALLET_WORDS); expect(text).not.toMatch(/SaaS|Manage Plan/i); }
      }
    }
  });

  it('no subscription means no banner and no chip', () => {
    expect(monthlyBannerView(null, TZ)).toBeNull();
    expect(monthlyChipView(null, TZ)).toBeNull();
  });
});

describe('compact validity chip', () => {
  it('shows the one date that matters in each state', () => {
    expect(monthlyChipView(sub({ state: 'trialing', trial_ends_at: '2026-12-20T10:00:00Z' }), TZ)!.text).toBe('Trial until 20 Dec 2026');
    expect(monthlyChipView(sub({}), TZ)!.text).toBe('Paid until 10 Jan 2027');
    expect(monthlyChipView(sub({ state: 'grace', grace_ends_at: '2027-01-14T12:00:00Z' }), TZ)!.text).toBe('Pay by 14 Jan 2027');
    expect(monthlyChipView(sub({ state: 'expired' }), TZ)!.text).toBe('Ended 10 Jan 2027');
    expect(monthlyChipView(sub({ state: 'cancelled' }), TZ)!.text).toBe('Cancelled');
    expect(monthlyChipView(sub({ cancel_at_period_end: true, cancel_effective_at: '2027-01-10T12:00:00Z' }), TZ)!.text).toBe('Ends 10 Jan 2027');
  });
});

describe('terminology helpers', () => {
  it('only the billing entry of a monthly restaurant is renamed', () => {
    const monthly = { billing_mode: 'monthly' as const };
    const payg = { billing_mode: 'prepaid' as const };
    expect(billingNavLabel('Wallet & Billing', '/billing', monthly)).toBe('Billing');
    expect(billingNavLabel('Wallet & Billing', '/billing', payg)).toBe('Wallet & Billing');
    expect(billingNavLabel('Wallet & Billing', '/billing', null)).toBe('Wallet & Billing');
    expect(billingNavLabel('Settings', '/settings', monthly)).toBe('Settings');
  });

  it('page title: Billing for monthly, unchanged for PAYG and for an unknown mode', () => {
    const config = getVerticalConfig('restaurant');
    expect(resolvePageTitle('/billing', config, '', { billing_mode: 'monthly' })).toBe('Billing');
    expect(resolvePageTitle('/billing', config, '', { billing_mode: 'prepaid' })).toBe('Wallet & Billing');
    expect(resolvePageTitle('/billing', config, '')).toBe('Wallet & Billing');
  });

  it('AI status line: monthly reasons never mention a wallet; PAYG wording is untouched', () => {
    for (const reason of ['SUBSCRIPTION_INACTIVE', 'FEATURE_NOT_IN_PLAN', 'ADMIN_OVERRIDE_DISABLED', 'ACCOUNT_NOT_OPERATIONAL', 'AI_REQUESTED_DISABLED', null, 'PLAN_NOT_CONFIGURED']) {
      expect(monthlyAiStatusLabel(reason, false, true)).not.toMatch(WALLET_WORDS);
    }
    expect(monthlyAiStatusLabel('SUBSCRIPTION_INACTIVE', false, true)).toBe('Stopped — Your subscription is not active');
    expect(monthlyAiStatusLabel('AI_REQUESTED_DISABLED', true, false)).toBe('Turned Off');
    expect(aiStatusLabel('PREPAID_TOP_UP_REQUIRED', false, true, true)).toBe('Paused — Top up your wallet to resume new AI orders');
  });
});

describe('plan restrictions: the lock reason follows the reported code', () => {
  const ent = (reason: string | null, over: object = {}) => ({ feature: 'analytics', state: 'not_purchased', allowed: false, source: 'monthly_plan', reason_code: reason, addon_sku: null, ends_at: null, ...over }) as any;
  it('maps each reason', () => {
    expect(monthlyLockFor(ent('FEATURE_NOT_IN_PLAN'))).toBe('not_in_plan');
    expect(monthlyLockFor(ent('SUBSCRIPTION_INACTIVE'))).toBe('subscription_inactive');
    expect(monthlyLockFor(ent('ACCOUNT_NOT_OPERATIONAL', { state: 'administratively_denied' }))).toBe('account_not_operational');
    expect(monthlyLockFor(ent('ADMIN_OVERRIDE_DISABLED', { state: 'administratively_denied' }))).toBe('admin_switch');
    expect(monthlyLockFor(ent(null, { allowed: true, state: 'core' }))).toBeNull();
    expect(monthlyLockFor(undefined)).toBe('unknown');
  });
  it('no lock copy mentions a wallet or an add-on shop', () => {
    for (const text of Object.values(MONTHLY_LOCK_COPY)) { expect(text).not.toMatch(WALLET_WORDS); expect(text).not.toMatch(/add-on/i); }
  });
});

function setStore(mode: 'monthly' | 'prepaid' | 'weekly', role = 'owner', entitlements?: Record<string, unknown>) {
  const store = useWorkspaceStore.getState();
  store.clearAuth();
  store.setBusinesses([{ id: 'a', role, access: { billing_mode: mode, trial_state: 'none', wallet_state: 'not_applicable', new_ai_orders_permitted: true, paid_features_restricted: false, reason_code: 'OK' } }] as any);
  store.setWorkspace({ id: 'a', name: 'Hub', vertical: 'restaurant', timezone: TZ, features: {}, entitlements } as any);
  store.setUser({ role: role as any });
}
const client = () => new QueryClient({ defaultOptions: { queries: { retry: false } } });

describe('app shell', () => {
  beforeEach(() => { localStorage.clear(); vi.clearAllMocks(); legacySubscription.value = undefined; });
  afterEach(cleanup);

  const shell = () => render(
    <QueryClientProvider client={client()}>
      <MemoryRouter><Routes><Route element={<AppShell />}><Route path="/" element={<div>page</div>} /></Route></Routes></MemoryRouter>
    </QueryClientProvider>,
  );

  it('a monthly restaurant sees the subscription banner (and no duplicate chip), with a link to the monthly Billing page', async () => {
    setStore('monthly');
    vi.mocked(subscriptionBillingApi.getOverview).mockResolvedValue(overview(sub({ state: 'expired' })));
    shell();
    const banner = await screen.findByTestId('monthly-subscription-banner');
    expect(banner.getAttribute('data-state')).toBe('expired');
    expect(screen.getByTestId('monthly-banner-cta').getAttribute('href')).toBe('/billing');
    expect(banner.textContent).not.toMatch(WALLET_WORDS);
    expect(screen.queryByTestId('monthly-validity-chip')).toBeNull();   // the banner already says it
    expect(screen.queryByTestId('wallet-banner')).toBeNull();
  });

  it('a monthly restaurant never sees the legacy SaaS plan banner, even if a legacy subscription row is expired', async () => {
    setStore('monthly');
    legacySubscription.value = { status: 'expired' };
    vi.mocked(subscriptionBillingApi.getOverview).mockResolvedValue(overview(sub({})));
    shell();
    await waitFor(() => expect(subscriptionBillingApi.getOverview).toHaveBeenCalled());
    expect(document.body.textContent).not.toMatch(/SaaS subscription|Renew \/ Manage Plan/);
  });

  it('a legacy weekly restaurant keeps the legacy banner and never calls or shows the monthly subscription', async () => {
    setStore('weekly');
    legacySubscription.value = { status: 'expired' };
    shell();
    expect(screen.getByText(/Your SaaS subscription has expired/)).toBeTruthy();
    expect(screen.getByText('Renew / Manage Plan')).toBeTruthy();
    expect(screen.queryByTestId('monthly-subscription-banner')).toBeNull();
    expect(screen.queryByTestId('monthly-validity-chip')).toBeNull();
    expect(subscriptionBillingApi.getOverview).not.toHaveBeenCalled();
  });

  it('a PAYG restaurant sees no subscription banner or chip and makes no subscription call (its wallet banners are covered elsewhere)', () => {
    setStore('prepaid');
    shell();
    expect(screen.queryByTestId('monthly-subscription-banner')).toBeNull();
    expect(screen.queryByTestId('monthly-validity-chip')).toBeNull();
    expect(subscriptionBillingApi.getOverview).not.toHaveBeenCalled();
  });

  it('staff who cannot read billing make no subscription call', () => {
    setStore('monthly', 'staff');
    shell();
    expect(subscriptionBillingApi.getOverview).not.toHaveBeenCalled();
  });
});

describe('navigation labels', () => {
  beforeEach(() => { localStorage.clear(); vi.clearAllMocks(); });
  afterEach(cleanup);

  it('monthly: Billing in the sidebar and the bottom-bar menu; PAYG: Wallet & Billing', () => {
    setStore('monthly');
    const monthly = render(<MemoryRouter><Sidebar /><MobileBottomNav /></MemoryRouter>);
    expect(screen.queryByText('Wallet & Billing')).toBeNull();
    expect(screen.getAllByText('Billing').length).toBeGreaterThan(0);
    monthly.unmount();

    setStore('prepaid');
    render(<MemoryRouter><Sidebar /><MobileBottomNav /></MemoryRouter>);
    expect(screen.getAllByText('Wallet & Billing').length).toBeGreaterThan(0);
  });
});

describe('locked feature screen', () => {
  afterEach(cleanup);
  const lockedEntitlement = (reason: string) => ({ analytics: { feature: 'analytics', state: 'not_purchased', allowed: false, source: 'monthly_plan', reason_code: reason, addon_sku: null, ends_at: null } });

  it('monthly: not-in-plan and inactive-subscription say so, with no wallet or add-on wording', () => {
    setStore('monthly', 'owner', lockedEntitlement('FEATURE_NOT_IN_PLAN'));
    const first = render(<QueryClientProvider client={client()}><MemoryRouter><PremiumLockedScreen feature="analytics" lock="not_purchased" /></MemoryRouter></QueryClientProvider>);
    expect(screen.getByTestId('premium-locked').getAttribute('data-monthly-reason')).toBe('not_in_plan');
    expect(first.container.textContent).toContain('not included in your current plan');
    expect(first.container.textContent).not.toMatch(WALLET_WORDS);
    first.unmount();

    setStore('monthly', 'owner', lockedEntitlement('SUBSCRIPTION_INACTIVE'));
    const second = render(<QueryClientProvider client={client()}><MemoryRouter><PremiumLockedScreen feature="analytics" lock="not_purchased" /></MemoryRouter></QueryClientProvider>);
    expect(second.container.textContent).toContain('subscription is not active');
    expect(screen.getByRole('link', { name: 'Open billing' }).getAttribute('href')).toBe('/billing');
  });

  it('PAYG keeps its own wording', () => {
    setStore('prepaid');
    const view = render(<MemoryRouter><PremiumLockedScreen feature="analytics" lock="not_purchased" /></MemoryRouter>);
    expect(view.container.textContent).toContain('Nothing is charged to your wallet');
  });
});

describe('AI usage indicator', () => {
  beforeEach(() => { localStorage.clear(); vi.clearAllMocks(); });
  afterEach(cleanup);
  const renderIndicator = () => render(<QueryClientProvider client={client()}><MemoryRouter><AiUsageIndicator /></MemoryRouter></QueryClientProvider>);

  it('shows consumed, limit and reset only when a limit applies', async () => {
    setStore('monthly');
    vi.mocked(subscriptionBillingApi.getOverview).mockResolvedValue(overview(sub({}), { applies: true, limit: 100, used_today: 37, remaining: 63, resets_at: '2026-12-11T19:00:00Z', timezone: TZ }));
    renderIndicator();
    expect((await screen.findByTestId('ai-usage-indicator')).textContent).toContain('37 of 100 AI replies used today');
    expect(screen.getByRole('progressbar').getAttribute('aria-valuenow')).toBe('37');
  });

  it('shows nothing without a limit, and nothing for PAYG', async () => {
    setStore('monthly');
    vi.mocked(subscriptionBillingApi.getOverview).mockResolvedValue(overview(sub({}), { applies: false, limit: null, used_today: null, remaining: null, resets_at: null, timezone: null }));
    const none = renderIndicator();
    await waitFor(() => expect(subscriptionBillingApi.getOverview).toHaveBeenCalled());
    expect(none.container.textContent).toBe('');
    none.unmount();
    vi.clearAllMocks();
    setStore('prepaid');
    const payg = renderIndicator();
    expect(payg.container.textContent).toBe('');
    expect(subscriptionBillingApi.getOverview).not.toHaveBeenCalled();
    expect(aiUsageSummary(null, TZ)).toBeNull();
  });
});

describe('top-bar chip never says "Paid until" for an unpaid period (QA-BILL-13)', () => {
  it('uses paid_until when the server sends it, and "Active until" when nothing was paid', () => {
    const base = { id: 's', state: 'active', started_at: null, trial_ends_at: null, covered_until: '2027-01-09T19:00:00+00:00', grace_ends_at: null, cancel_at_period_end: false, cancel_effective_at: null, plan: null, covering_period: null, scheduled_change: null, flags: { invoice_open: false, payment_pending: false, cancel_at_period_end: false, in_grace: false, access_inactive: false } } as any;
    expect(monthlyChipView({ ...base, paid_until: null }, 'Asia/Karachi')!.text).toBe('Active until 10 Jan 2027');
    expect(monthlyChipView({ ...base, paid_until: '2027-01-09T19:00:00+00:00' }, 'Asia/Karachi')!.text).toBe('Paid until 10 Jan 2027');
  });
});
