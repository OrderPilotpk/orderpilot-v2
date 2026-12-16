// @vitest-environment jsdom
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { cleanup, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { MemoryRouter } from 'react-router-dom';
import { useWorkspaceStore } from '../store/workspace.store';
import { ModuleLockNotice } from '../components/shared/ModuleLockNotice';
import { Sidebar } from '../components/layout/Sidebar';
import { UpgradeRequestsPanel, upgradeRequestsApi, type UpgradeRequestRow } from '../features/superadmin/finance/subscriptions/UpgradeRequestsPanel';
import type { EntitlementState, FeatureEntitlement } from '../types';

vi.mock('../hooks/useInbox', () => ({ useInbox: () => ({ conversations: [] }) }));
vi.mock('../api/workspace.api', () => ({ workspaceApi: { getWorkspace: vi.fn() } }));
vi.mock('../api/auth.api', async (importOriginal) => {
  const actual = await importOriginal<typeof import('../api/auth.api')>();
  return { ...actual, authApi: { ...actual.authApi, me: vi.fn(), logout: vi.fn() } };
});
const getRecommendations = vi.fn();
vi.mock('../features/billing/subscription/subscriptionBillingApi', () => ({
  subscriptionBillingApi: { getRecommendations: (...a: unknown[]) => getRecommendations(...a), requestUpgrade: vi.fn(), withdrawUpgrade: vi.fn() },
}));

const ent = (feature: string, allowed: boolean, reason: string | null = null): FeatureEntitlement => ({
  feature, state: (allowed ? 'core' : 'not_purchased') as EntitlementState, allowed, source: 'monthly_plan', reason_code: reason, addon_sku: null, ends_at: null,
});

/** What Laravel reports per package: WhatsApp-only, a completely WhatsApp-free QR + Web, a branded menu only, and premium. */
const PACKAGES: Record<string, string[]> = {
  whatsappOnly: ['meta_cloud_api', 'whatsapp_gateway', 'ai_bot', 'order_placement', 'knowledge_faqs', 'menu_flyer_processing'],
  qrWeb: ['public_storefront', 'web_ordering', 'table_ordering', 'website_customization'],
  brandedMenu: ['public_storefront', 'website_customization'],
  premium: ['meta_cloud_api', 'whatsapp_gateway', 'ai_bot', 'order_placement', 'knowledge_faqs', 'menu_flyer_processing', 'public_storefront', 'web_ordering', 'table_ordering', 'website_customization', 'analytics'],
};
const ALL = ['meta_cloud_api', 'whatsapp_gateway', 'ai_bot', 'order_placement', 'knowledge_faqs', 'menu_flyer_processing', 'public_storefront', 'web_ordering', 'table_ordering', 'website_customization', 'analytics'];

function open(pkg: keyof typeof PACKAGES, role = 'owner') {
  const entitlements: Record<string, FeatureEntitlement> = {};
  for (const f of ALL) entitlements[f] = ent(f, PACKAGES[pkg].includes(f), PACKAGES[pkg].includes(f) ? null : 'FEATURE_NOT_IN_PLAN');
  const s = useWorkspaceStore.getState();
  s.clearAuth();
  s.setBusinesses([{ id: 'b1', role, access: { billing_mode: 'monthly', trial_state: 'none', wallet_state: 'none', new_ai_orders_permitted: true, paid_features_restricted: false, reason_code: 'MONTHLY' } }] as any);
  s.setWorkspace({ id: 'b1', name: 'Hub', vertical: 'restaurant', features: Object.fromEntries(ALL.map((f) => [f, PACKAGES[pkg].includes(f)])), entitlements } as any);
  s.setUser({ role: role as any });
}
const wrap = (ui: React.ReactElement) => render(<QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}><MemoryRouter>{ui}</MemoryRouter></QueryClientProvider>);

beforeEach(() => {
  localStorage.clear();
  getRecommendations.mockReset().mockResolvedValue({ feature: 'x', label: null, description: null, plans: [], pending_request: null });
});
afterEach(cleanup);

describe('every commercial module locks the same way in all four packages', () => {
  const MODULES = ['whatsapp_gateway', 'meta_cloud_api', 'ai_bot', 'order_placement', 'menu_flyer_processing', 'public_storefront', 'web_ordering', 'website_customization', 'table_ordering'] as const;
  for (const pkg of Object.keys(PACKAGES)) {
    it(`${pkg}: a notice shows exactly for the modules the plan lacks, with the plan-exclusion wording and the plans that unlock them`, async () => {
      open(pkg);
      wrap(<>{MODULES.map((m) => <ModuleLockNotice key={m} feature={m} />)}</>);
      for (const m of MODULES) {
        const shown = screen.queryByTestId(`module-lock-${m}`) !== null;
        expect(shown, `${pkg}/${m}`).toBe(!PACKAGES[pkg].includes(m));
        if (shown) expect(screen.getByTestId(`module-lock-${m}`).getAttribute('data-monthly-reason')).toBe('not_in_plan');
      }
      const lockedCount = MODULES.filter((m) => !PACKAGES[pkg].includes(m)).length;
      expect(screen.queryAllByTestId('change-plan-open')).toHaveLength(lockedCount);   // each lock offers Change plan; plans load only when it opens
      expect(getRecommendations).not.toHaveBeenCalled();
    });
  }

  it('says why, per cause: expired, switched off, not available', () => {
    open('premium');
    const cases: [string, string][] = [['SUBSCRIPTION_INACTIVE', 'subscription_inactive'], ['ADMIN_OVERRIDE_DISABLED', 'admin_switch'], ['FEATURE_NOT_AVAILABLE', 'unavailable'], ['FEATURE_DEPENDENCY_UNMET', 'not_in_plan']];
    for (const [code, reason] of cases) {
      const s = useWorkspaceStore.getState();
      s.setWorkspace({ ...s.currentWorkspace, entitlements: { ...s.currentWorkspace.entitlements, ai_bot: ent('ai_bot', false, code) } } as any);
      const view = wrap(<ModuleLockNotice feature="ai_bot" />);
      expect(screen.getByTestId('module-lock-ai_bot').getAttribute('data-monthly-reason')).toBe(reason);
      view.unmount();
    }
  });

  it('PAYG and weekly restaurants never see a plan notice, and neither does a restaurant told nothing', () => {
    open('whatsappOnly');
    const s = useWorkspaceStore.getState();
    s.setBusinesses([{ id: 'b1', role: 'owner', access: { billing_mode: 'prepaid', trial_state: 'expired', wallet_state: 'sufficient', new_ai_orders_permitted: true, paid_features_restricted: false, reason_code: 'PREPAID_FUNDED' } }] as any);
    wrap(<ModuleLockNotice feature="web_ordering" />);
    expect(screen.queryByTestId('module-lock-web_ordering')).toBeNull();
    cleanup();
    open('whatsappOnly');
    const w = useWorkspaceStore.getState();
    w.setWorkspace({ ...w.currentWorkspace, features: {}, entitlements: undefined } as any);
    wrap(<ModuleLockNotice feature="web_ordering" />);
    expect(screen.queryByTestId('module-lock-web_ordering')).toBeNull();
  });

  it('the sidebar locks WhatsApp Inbox in a WhatsApp-free package and keeps the entry visible', () => {
    open('qrWeb');
    wrap(<Sidebar />);
    expect(screen.getAllByText('WhatsApp').length).toBeGreaterThan(0);
    expect(screen.getAllByTestId('lock-inbox').length).toBeGreaterThan(0);
    cleanup();
    open('whatsappOnly');
    wrap(<Sidebar />);
    expect(screen.queryAllByTestId('lock-inbox')).toHaveLength(0);
    expect(screen.getAllByTestId('lock-website').length).toBeGreaterThan(0);
    expect(screen.getAllByTestId('lock-tables').length).toBeGreaterThan(0);
  });
});

const row = (over: Partial<UpgradeRequestRow> = {}): UpgradeRequestRow => ({
  id: 'r1', status: 'pending', feature: 'website_customization', note: 'We want our colours', resolution_note: null, created_at: '2026-12-10T09:00:00Z', resolved_at: null,
  restaurant: { id: 'b1', name: 'Karachi Kitchen', slug: 'karachi-kitchen', city: 'Karachi' },
  current_plan: { version_id: 'v0', name: 'WhatsApp', price_minor: 300000, features: [] }, requested_plan: { version_id: 'v1', name: 'QR and Web', price_minor: 400000, features: [] },
  price_delta_minor: 100000, scheduled_effective_start: null, activated: false, subscription_scheduled_for: null, ...over,
});

describe('SuperAdmin upgrade requests', () => {
  it('lists pending requests with restaurant, current and requested plans, and approves with a reason', async () => {
    const list = vi.spyOn(upgradeRequestsApi, 'list').mockResolvedValue([row()]);
    const approve = vi.spyOn(upgradeRequestsApi, 'approve').mockResolvedValue({ scheduled_effective_start: '2027-01-01T00:00:00Z' });
    wrap(<UpgradeRequestsPanel />);
    const card = await screen.findByTestId('upgrade-row');
    expect(within(card).getByText('Karachi Kitchen')).toBeTruthy();
    expect(within(card).getByTestId('upgrade-current').textContent).toMatch(/WhatsApp · Rs\. 3,000/);
    expect(within(card).getByTestId('upgrade-requested').textContent).toMatch(/QR and Web · Rs\. 4,000/);
    expect(card.textContent).toContain('Website customization');
    expect(list).toHaveBeenCalledWith('pending');

    fireEvent.click(within(card).getByTestId('upgrade-approve'));
    const confirm = await screen.findByTestId('upgrade-decision-confirm');
    expect((confirm as HTMLButtonElement).disabled).toBe(true);   // a reason is required
    fireEvent.change(screen.getByLabelText('Reason'), { target: { value: 'Agreed with the owner' } });
    fireEvent.click(confirm);
    await waitFor(() => expect(approve).toHaveBeenCalledWith('r1', 'Agreed with the owner'));
  });

  it('rejects with a reason and shows closed requests with their outcome and scheduled activation', async () => {
    const reject = vi.spyOn(upgradeRequestsApi, 'reject').mockResolvedValue({ status: 'declined' });
    vi.spyOn(upgradeRequestsApi, 'list').mockImplementation(async (status) => (status === 'pending' ? [row()] : [
      row({ id: 'r2', status: 'approved', resolution_note: 'ok', scheduled_effective_start: '2027-01-01T00:00:00Z', subscription_scheduled_for: '2027-01-01T00:00:00Z' }),
      row({ id: 'r3', status: 'approved', activated: true }),
      row({ id: 'r4', status: 'declined', resolution_note: 'Not this plan' }),
    ]));
    wrap(<UpgradeRequestsPanel />);
    fireEvent.click(await screen.findByTestId('upgrade-reject'));
    fireEvent.change(await screen.findByLabelText('Reason'), { target: { value: 'Not this plan' } });
    fireEvent.click(screen.getByTestId('upgrade-decision-confirm'));
    await waitFor(() => expect(reject).toHaveBeenCalledWith('r1', 'Not this plan'));
    cleanup();

    wrap(<UpgradeRequestsPanel />);
    fireEvent.click(await screen.findByTestId('upgrade-view-all'));
    await waitFor(() => expect(screen.getAllByTestId('upgrade-row')).toHaveLength(3));
    const outcomes = screen.getAllByTestId('upgrade-outcome').map((n) => n.textContent ?? '');
    expect(outcomes[0]).toMatch(/Scheduled for/);
    expect(outcomes[1]).toMatch(/Active now/);
    expect(outcomes[2]).toMatch(/Not this plan/);
    expect(screen.queryByTestId('upgrade-approve')).toBeNull();   // closed requests offer no decision
  });

  it('shows an empty queue', async () => {
    vi.spyOn(upgradeRequestsApi, 'list').mockResolvedValue([]);
    wrap(<UpgradeRequestsPanel />);
    expect(await screen.findByTestId('upgrade-empty')).toBeTruthy();
  });
});
