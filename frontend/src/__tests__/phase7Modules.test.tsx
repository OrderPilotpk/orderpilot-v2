// @vitest-environment jsdom
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { MemoryRouter } from 'react-router-dom';
import { useWorkspaceStore } from '../store/workspace.store';
import { premiumLockFor } from '../lib/premiumAccess';
import { PremiumFeatureGuard } from '../components/shared/PremiumFeatureGuard';
import { Sidebar } from '../components/layout/Sidebar';
import { MobileBottomNav } from '../components/layout/MobileBottomNav';
import type { EntitlementState, FeatureEntitlement } from '../types';

vi.mock('../hooks/useInbox', () => ({ useInbox: () => ({ conversations: [] }) }));
vi.mock('../api/workspace.api', () => ({ workspaceApi: { getWorkspace: vi.fn() } }));
vi.mock('../api/auth.api', async (importOriginal) => {
  const actual = await importOriginal<typeof import('../api/auth.api')>();
  return { ...actual, authApi: { ...actual.authApi, me: vi.fn(), logout: vi.fn() } };
});
const getRecommendations = vi.fn();
const requestUpgrade = vi.fn();
vi.mock('../features/billing/subscription/subscriptionBillingApi', () => ({
  subscriptionBillingApi: { getRecommendations: (...a: unknown[]) => getRecommendations(...a), requestUpgrade: (...a: unknown[]) => requestUpgrade(...a), withdrawUpgrade: vi.fn() },
}));

const ent = (feature: string, allowed: boolean, reason: string | null = null, state: EntitlementState = allowed ? 'core' : 'not_purchased'): FeatureEntitlement => ({
  feature, state, allowed, source: 'monthly_plan', reason_code: reason, addon_sku: null, ends_at: null,
});

/** What Laravel reports for the three package shapes (and a custom one): the dashboard only presents it. */
const PACKAGES = {
  whatsappOnly: { ai_bot: true, table_ordering: false, website_customization: false },
  qrWeb: { ai_bot: false, table_ordering: true, website_customization: true },
  premium: { ai_bot: true, table_ordering: true, website_customization: true },
  custom: { ai_bot: false, table_ordering: false, website_customization: true },
} as const;

function open(pkg: keyof typeof PACKAGES, role = 'owner', over: Record<string, FeatureEntitlement> = {}) {
  const flags = PACKAGES[pkg];
  const entitlements: Record<string, FeatureEntitlement> = {};
  for (const [k, v] of Object.entries(flags)) entitlements[k] = ent(k, v, v ? null : 'FEATURE_NOT_IN_PLAN');
  const s = useWorkspaceStore.getState();
  s.clearAuth();
  s.setBusinesses([{ id: 'b1', role, access: { billing_mode: 'monthly', trial_state: 'none', wallet_state: 'none', new_ai_orders_permitted: true, paid_features_restricted: false, reason_code: 'MONTHLY' } }] as any);
  s.setWorkspace({ id: 'b1', name: 'Hub', vertical: 'restaurant', billingModel: 'monthly_subscription', features: { ...flags, analytics: true, knowledge_faqs: true }, entitlements: { ...entitlements, ...over } } as any);
  s.setUser({ role: role as any });
}

const wrap = (ui: React.ReactElement) => render(<QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}><MemoryRouter>{ui}</MemoryRouter></QueryClientProvider>);
const mounted = vi.fn();
const Probe = () => { mounted(); return <div>page</div>; };

beforeEach(() => {
  localStorage.clear(); mounted.mockClear();
  getRecommendations.mockReset().mockResolvedValue({
    feature: 'website_customization', label: 'Website customization', description: 'x', pending_request: null,
    plans: [
      { slug: 'qr-web', name: 'QR and Web', description: null, plan_id: 'p1', plan_version_id: 'v1', is_current: false, price: { amount_minor: 400000, currency: 'PKR', interval: 'month' }, features: [] },
      { slug: 'premium', name: 'Premium', description: null, plan_id: 'p2', plan_version_id: 'v2', is_current: false, price: { amount_minor: 900000, currency: 'PKR', interval: 'month' }, features: [] },
    ],
  });
  requestUpgrade.mockReset().mockResolvedValue({ id: 'r1', feature: 'website_customization', plan_version_id: 'v1', status: 'pending', note: null, resolution_note: null });
});
afterEach(cleanup);

describe('tabs stay visible and are locked by entitlement, in every package', () => {
  it.each([
    ['whatsappOnly', true, true],
    ['qrWeb', false, false],
    ['premium', false, false],
    ['custom', true, false],
  ] as const)('%s: Table & QR locked=%s, Website locked=%s', (pkg, tablesLocked, websiteLocked) => {
    open(pkg);
    const f = PACKAGES[pkg];
    expect(premiumLockFor('table_ordering', undefined, false, { table_ordering: ent('table_ordering', f.table_ordering, 'FEATURE_NOT_IN_PLAN') }) !== null).toBe(tablesLocked);
    wrap(<Sidebar />);
    expect(screen.getAllByText('Table & QR').length).toBeGreaterThan(0);   // never hidden
    expect(screen.getAllByText('Website').length).toBeGreaterThan(0);
    expect(screen.queryAllByTestId('lock-tables').length > 0).toBe(tablesLocked);
    expect(screen.queryAllByTestId('lock-website').length > 0).toBe(websiteLocked);
  });

  it.each([['whatsappOnly', true, true], ['qrWeb', false, false]] as const)('mobile %s: the same locks in the More sheet', (pkg, tablesLocked, websiteLocked) => {
    open(pkg);
    wrap(<MobileBottomNav />);
    fireEvent.click(screen.getByLabelText('More sections'));
    expect(screen.getAllByText('Table & QR').length).toBeGreaterThan(0);
    expect(screen.getAllByText('Website').length).toBeGreaterThan(0);
    expect(screen.queryAllByTestId('lock-tables').length > 0).toBe(tablesLocked);
    expect(screen.queryAllByTestId('lock-website').length > 0).toBe(websiteLocked);
  });

  it('a restaurant that was not told anything yet (PAYG, older server) is never locked out of these two tabs', () => {
    expect(premiumLockFor('table_ordering', {}, false, undefined)).toBeNull();
    expect(premiumLockFor('website_customization', undefined, false, undefined)).toBeNull();
  });
});

describe('a locked screen says why, with the four causes told apart', () => {
  it.each([
    ['FEATURE_NOT_IN_PLAN', 'not_in_plan', /not included in your current plan/],
    ['SUBSCRIPTION_INACTIVE', 'subscription_inactive', /subscription is not active/],
    ['ADMIN_OVERRIDE_DISABLED', 'admin_switch', /OrderPilot has turned this feature off/],
    ['FEATURE_NOT_AVAILABLE', 'unavailable', /not available yet/],
  ] as const)('%s', (code, reason, copy) => {
    open('whatsappOnly', 'owner', { website_customization: ent('website_customization', false, code, code === 'FEATURE_NOT_AVAILABLE' ? 'unavailable' : code === 'ADMIN_OVERRIDE_DISABLED' ? 'administratively_denied' : 'not_purchased') });
    wrap(<PremiumFeatureGuard feature="website_customization"><Probe /></PremiumFeatureGuard>);
    expect(screen.getByTestId('premium-locked').getAttribute('data-monthly-reason')).toBe(reason);
    expect(screen.getByText(copy)).toBeTruthy();
    expect(mounted).not.toHaveBeenCalled();
  });

  it('only a plan exclusion offers plans; expiry points to billing instead', async () => {
    open('whatsappOnly', 'owner', { website_customization: ent('website_customization', false, 'SUBSCRIPTION_INACTIVE') });
    wrap(<PremiumFeatureGuard feature="website_customization"><Probe /></PremiumFeatureGuard>);
    expect(screen.getByText('Open billing')).toBeTruthy();
    expect(screen.queryByTestId('unlock-plans')).toBeNull();
    expect(getRecommendations).not.toHaveBeenCalled();
  });
});

describe('benefits and dynamic plan recommendations', () => {
  it('shows what the feature gives and a Change plan window with every published plan; the owner can choose one', async () => {
    open('whatsappOnly', 'owner');
    wrap(<PremiumFeatureGuard feature="website_customization"><Probe /></PremiumFeatureGuard>);
    expect(screen.getByTestId('feature-benefits').textContent).toMatch(/colours and fonts/);
    await waitFor(() => expect(getRecommendations).toHaveBeenCalledWith('website_customization'));   // the full page lists the plans that include it

    fireEvent.click(screen.getByTestId('change-plan-open'));
    expect(await screen.findByTestId('plan-card-qr-web')).toBeTruthy();
    expect(screen.getByTestId('plan-card-premium').textContent).toMatch(/Rs\. 9,000/);
    expect(getRecommendations).toHaveBeenCalledWith('plan_change');

    fireEvent.click(screen.getByTestId('choose-qr-web'));
    await waitFor(() => expect(requestUpgrade).toHaveBeenCalledWith('plan_change', 'v1', 'Asked from Website'));
  });

  it('a manager sees the plans but cannot choose; a pending request is shown instead of the button', async () => {
    open('whatsappOnly', 'manager');
    wrap(<PremiumFeatureGuard feature="website_customization"><Probe /></PremiumFeatureGuard>);
    fireEvent.click(screen.getByTestId('change-plan-open'));
    expect(await screen.findByTestId('plan-card-qr-web')).toBeTruthy();
    expect(screen.queryByTestId('choose-qr-web')).toBeNull();
    expect(screen.getByText('Only the restaurant owner can ask for a plan change.')).toBeTruthy();
    cleanup();

    getRecommendations.mockResolvedValue({
      feature: 'plan_change', label: null, description: null, plans: [{ slug: 'qr-web', name: 'QR and Web', description: null, plan_id: 'p1', plan_version_id: 'v1', is_current: false, price: { amount_minor: 400000, currency: 'PKR', interval: 'month' }, features: [] }],
      pending_request: { id: 'r1', feature: 'plan_change', plan_version_id: 'v1', status: 'pending', note: null, resolution_note: null },
    });
    open('whatsappOnly', 'owner');
    wrap(<PremiumFeatureGuard feature="website_customization"><Probe /></PremiumFeatureGuard>);
    fireEvent.click(screen.getByTestId('change-plan-open'));
    expect(await screen.findByTestId('upgrade-pending')).toBeTruthy();
    expect(screen.getByText('Request sent')).toBeTruthy();
    expect(screen.queryByTestId('choose-qr-web')).toBeNull();
  });

  it('opens and mounts the page in a package that includes the feature', () => {
    open('qrWeb');
    wrap(<PremiumFeatureGuard feature="website_customization"><Probe /></PremiumFeatureGuard>);
    expect(mounted).toHaveBeenCalled();
    expect(screen.queryByTestId('premium-locked')).toBeNull();
  });
});
