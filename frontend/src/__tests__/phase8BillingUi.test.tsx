// @vitest-environment jsdom
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { cleanup, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { MemoryRouter, Route, Routes } from 'react-router-dom';
import { useWorkspaceStore } from '../store/workspace.store';
import { walletBillingApi } from '../features/settings/api/walletBillingApi';
import { billingSummaryApi, type BillingSummary, type BillingSummaryEntitlement } from '../features/settings/api/billingSummaryApi';
import { WalletBillingSettings } from '../features/settings/components/WalletBillingSettings';
import { AppShell } from '../components/layout/AppShell';
import { mapWorkspace as mapWorkspaceForTest } from '../api/workspace.api';
import {
  accessView, aiOrdersView, clockOffsetMs, entitlementRow, formatInZone, formatRemaining, remainingMs, trialView, walletNote,
} from '../lib/billingDisplay';
import type { AccessStatus } from '../types';

vi.mock('../features/settings/api/walletBillingApi', async (importOriginal) => {
  const actual = await importOriginal<typeof import('../features/settings/api/walletBillingApi')>();
  return { ...actual, walletBillingApi: { getOverview: vi.fn(), getTopUps: vi.fn(), getReceivingAccounts: vi.fn(), submitTopUp: vi.fn() } };
});
vi.mock('../features/settings/api/billingSummaryApi', async (importOriginal) => {
  const actual = await importOriginal<typeof import('../features/settings/api/billingSummaryApi')>();
  return { ...actual, billingSummaryApi: { get: vi.fn() } };
});
vi.mock('../components/layout/Sidebar', () => ({ Sidebar: () => null }));
vi.mock('../components/layout/Topbar', () => ({ Topbar: () => null }));
vi.mock('../components/layout/WhatsAppReconnectBanner', () => ({ WhatsAppReconnectBanner: () => null }));
vi.mock('../features/alerts/OrderAlertCenter', () => ({ OrderAlertCenter: () => null }));
vi.mock('../hooks/useSubscription', () => ({ useSubscription: () => ({ subscription: undefined }) }));

const wallet = vi.mocked(walletBillingApi);
const summaryApi = vi.mocked(billingSummaryApi);

/**
 * Phase 8: the restaurant billing screen DISPLAYS what Laravel decided (trial dates, wallet, AI admission, commercial access,
 * entitlements). It never grants access, never derives a deadline, and counts down on the server clock.
 */
const ent = (feature: string, state: BillingSummaryEntitlement['state'], extra: Partial<BillingSummaryEntitlement> = {}): BillingSummaryEntitlement => ({
  feature, name: feature.replace('_', ' '), state, allowed: ['core', 'trial', 'paid_addon'].includes(state), source: 'catalog', reason_code: null, addon_sku: null, ends_at: null, ...extra,
});

function summary(over: Partial<BillingSummary> = {}): BillingSummary {
  return {
    server_time: '2026-12-01T12:00:00+00:00', billing_model: 'payg', timezone: 'Asia/Karachi',
    trial: { state: 'ended', started_at: '2026-11-10T14:00:00+00:00', ends_at: '2026-11-24T14:00:00+00:00' },
    ai_orders: { new_orders_permitted: false, reason_code: 'PREPAID_TOP_UP_REQUIRED' },
    commercial_access: { state: 'not_applicable', reason_code: 'LIFECYCLE_OFF', enforced: false, grace_started_at: null, grace_ends_at: null, public_ordering: { table_qr: true, web: true } },
    entitlements: [ent('ai_bot', 'core'), ent('table_ordering', 'core'), ent('broadcast', 'unavailable')],
    addon_purchases_enabled: false, addon_periods: [],
    wallet: { currency: 'PKR', balance_minor: 0, reserved_minor: 0, available_minor: 0, pending_topups: 0 },
    ...over,
  };
}

const graceAccess = (endsAt = '2026-12-03T12:00:00+00:00') => ({
  state: 'grace', reason_code: 'INSUFFICIENT_FUNDS', enforced: true, grace_started_at: '2026-11-30T12:00:00+00:00', grace_ends_at: endsAt, public_ordering: { table_qr: true, web: true },
});
const pausedAccess = (channels = { table_qr: false, web: false }) => ({
  state: 'paused', reason_code: 'GRACE_ELAPSED', enforced: true, grace_started_at: '2026-11-25T12:00:00+00:00', grace_ends_at: '2026-11-28T12:00:00+00:00', public_ordering: channels,
});

const access = (over: Partial<AccessStatus> = {}): AccessStatus => ({
  billing_mode: 'prepaid', trial_state: 'expired', wallet_state: 'insufficient', new_ai_orders_permitted: false, paid_features_restricted: true, reason_code: 'PREPAID_TOP_UP_REQUIRED', ...over,
});

function openRestaurant(id: string, role: string, status: AccessStatus | undefined, extra: Record<string, unknown> = {}) {
  const store = useWorkspaceStore.getState();
  store.clearAuth();
  store.setBusinesses([{ id, role, access: status }]);
  store.setWorkspace({ id, name: 'Hub', timezone: 'Asia/Karachi', ...extra } as any);
  store.setUser({ role: role as any });
}

function walletOverview(balance = 0, reserved = 0, pending = 0) {
  return { wallet: { currency: 'PKR', balance_minor: balance, reserved_minor: reserved, available_minor: balance - reserved }, minimum_topup_minor: 50_000, payment_methods: ['jazzcash'], pending_topups: pending };
}

function wrap(ui: React.ReactElement) {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
  return render(<QueryClientProvider client={client}><MemoryRouter>{ui}</MemoryRouter></QueryClientProvider>);
}

beforeEach(() => {
  localStorage.clear();
  wallet.getOverview.mockResolvedValue(walletOverview() as any);
  wallet.getTopUps.mockResolvedValue({ data: [], meta: { current_page: 1, last_page: 1, per_page: 10, total: 0 } } as any);
  wallet.getReceivingAccounts.mockResolvedValue([{ id: 'a1', method: 'jazzcash', label: 'JazzCash', account_title: 'OrderPilot', account_number: '0300', iban: null, raast_id: null, provider_name: null, instructions: null }] as any);
});
afterEach(() => { cleanup(); vi.useRealTimers(); vi.clearAllMocks(); });

// ---- pure display logic ---------------------------------------------------------------------------------------------

describe('time is read on the server clock, never promising more than the server allows', () => {
  it('rounds the remaining time down', () => {
    expect(formatRemaining(59_999)).toBe('less than a minute');
    expect(formatRemaining(60_000)).toBe('1 minute');
    expect(formatRemaining(2 * 3_600_000 + 59 * 60_000 + 59_999)).toBe('2 hours 59 minutes');
    expect(formatRemaining(3 * 86_400_000 - 1)).toBe('2 days 23 hours');
    expect(formatRemaining(86_400_000)).toBe('1 day');
  });

  it('ignores a wrong device clock: the deadline is measured from server_time', () => {
    const received = Date.parse('2026-12-01T14:30:00Z'); // the device runs 2.5 hours fast
    const offset = clockOffsetMs('2026-12-01T12:00:00Z', received);
    expect(remainingMs('2026-12-01T14:00:00Z', offset, received)).toBe(2 * 3_600_000);
    expect(remainingMs('2026-12-01T14:00:00Z', offset, received + 2 * 3_600_000)).toBe(0);
    expect(remainingMs(null, offset, received)).toBeNull();
    expect(clockOffsetMs('not a date', received)).toBe(0);
  });

  it('shows instants in the restaurant time zone', () => {
    expect(formatInZone('2026-12-04T14:00:00+00:00', 'Asia/Karachi')).toMatch(/4 Dec 2026.*7:00\s?(pm|PM)/);
    expect(formatInZone('2026-12-04T14:00:00+00:00', 'Not/AZone')).toMatch(/2:00\s?(pm|PM)/);
    expect(formatInZone(null, 'Asia/Karachi')).toBe('');
  });
});

describe('the trial', () => {
  const at = (iso: string) => Date.parse(iso);
  it('is active up to its last second and ended exactly at trial_ends_at (end exclusive)', () => {
    const s = summary({ trial: { state: 'active', started_at: '2026-11-20T14:00:00+00:00', ends_at: '2026-12-04T14:00:00+00:00' } });
    const offset = clockOffsetMs(s.server_time, at('2026-12-01T12:00:00Z'));
    const running = trialView(s, offset, at('2026-12-01T12:00:00Z'));
    expect([running.kind, running.title]).toEqual(['active', 'Free trial — 3 days 2 hours left']);
    expect(running.detail).toContain('Your 14-day free trial ends on 4 Dec 2026');
    expect(trialView(s, offset, at('2026-12-04T13:59:59Z')).title).toBe('Free trial — less than a minute left');
    const atEnd = trialView(s, offset, at('2026-12-04T14:00:00Z'));
    expect([atEnd.kind, atEnd.stale]).toEqual(['ended', true]); // the server said active: re-read, never extend
  });

  it('a top-up made during the trial is shown as money for after the trial, never as spendable now', () => {
    const s = summary({ trial: { state: 'active', started_at: '2026-11-20T14:00:00+00:00', ends_at: '2026-12-04T14:00:00+00:00' } });
    expect(walletNote(s, { balance_minor: 500_000, reserved_minor: 0, pending_topups: 0 })).toContain('used only for commissions on orders placed after your trial ends');
    expect(walletNote(summary(), { balance_minor: -30_000, reserved_minor: 0, pending_topups: 0 })).toContain('below zero after a reversed top-up');
    expect(walletNote(summary(), { balance_minor: 10_000, reserved_minor: 10_000, pending_topups: 1 })).toMatch(/held for open orders.*awaiting verification/);
    expect(walletNote(summary(), { balance_minor: 10_000, reserved_minor: 0, pending_topups: 0 })).toBeNull();
  });
});

describe('new WhatsApp AI orders', () => {
  it('offers a top-up only when verified funds are what is missing', () => {
    expect(aiOrdersView(summary())).toMatchObject({ tone: 'warn', topUp: true, title: 'New WhatsApp AI orders are paused' });
    expect(aiOrdersView(summary({ ai_orders: { new_orders_permitted: false, reason_code: 'PRICING_UNAVAILABLE' } }))).toMatchObject({ topUp: false });
    expect(aiOrdersView(summary({ ai_orders: { new_orders_permitted: false, reason_code: 'PRICING_UNAVAILABLE' } })).detail).toContain('adding funds will not fix this');
    expect(aiOrdersView(summary({ ai_orders: { new_orders_permitted: false, reason_code: 'PREPAID_FUNDED' } }))).toMatchObject({ tone: 'neutral', topUp: false });
    expect(aiOrdersView(summary({ trial: { state: 'active', started_at: null, ends_at: '2026-12-04T14:00:00+00:00' }, ai_orders: { new_orders_permitted: true, reason_code: 'TRIAL_ACTIVE' } })).detail).toContain('no commission');
  });
});

describe('commercial access is shown only when the server applies it', () => {
  it('shows nothing while the lifecycle is off, only observing, healthy or not reported', () => {
    expect(accessView(summary().commercial_access, 'UTC')).toBeNull();
    expect(accessView({ ...graceAccess(), enforced: false }, 'UTC')).toBeNull();
    expect(accessView({ ...graceAccess(), state: 'healthy' }, 'UTC')).toBeNull();
    expect(accessView(undefined, 'UTC')).toBeNull();
    expect(accessView(null, 'UTC')).toBeNull();
  });

  it('grace carries the server deadline; paused lists exactly the closed channels', () => {
    const grace = accessView(graceAccess(), 'Asia/Karachi')!;
    expect([grace.state, grace.deadlineIso]).toEqual(['grace', '2026-12-03T12:00:00+00:00']);
    expect(grace.detail).toMatch(/by 3 Dec 2026.*5:00\s?(pm|PM)/);
    const paused = accessView(pausedAccess({ table_qr: true, web: false }), 'UTC')!;
    expect(paused.title).toBe('New online orders are paused');
    expect(paused.detail).toContain('New web orders are paused');
    expect(paused.detail).not.toContain('table QR');
    expect(accessView(pausedAccess(), 'UTC')!.detail).toContain('New table QR and web orders are paused');
    expect(paused.detail).toContain('order history and billing stay available');
  });
});

describe('entitlements', () => {
  it('labels every Phase 6 state, including paid-but-paused, and never offers an unopened purchase', () => {
    const row = (e: BillingSummaryEntitlement, enabled = false, paused = false) => entitlementRow(e, enabled, 'UTC', paused).label;
    expect(row(ent('ai_bot', 'core'))).toBe('Included');
    expect(row(ent('table_ordering', 'trial'))).toBe('Included during your free trial');
    expect(row(ent('table_ordering', 'paid_addon', { ends_at: '2027-01-01T00:00:00+00:00' }))).toMatch(/^Paid add-on until 1 Jan 2027/);
    expect(row(ent('table_ordering', 'paid_addon', { ends_at: '2027-01-01T00:00:00+00:00' }), false, true)).toMatch(/top up your wallet to resume order-taking/);
    expect(row(ent('voice_ordering', 'not_purchased'))).toBe('Add-on — purchases are not open yet');
    expect(row(ent('voice_ordering', 'not_purchased'), true)).toBe('Add-on — not purchased');
    expect(row(ent('analytics', 'administratively_denied'))).toBe('Turned off by OrderPilot');
    expect(row(ent('broadcast', 'unavailable'))).toBe('Not available yet');
  });
});

// ---- the billing screen ---------------------------------------------------------------------------------------------

describe('the PAYG billing screen', () => {
  it('during the trial: exact end date, funds labelled for after the trial, no top-up pressure', async () => {
    openRestaurant('a', 'owner', access({ trial_state: 'active', reason_code: 'TRIAL_ACTIVE', new_ai_orders_permitted: true }));
    wallet.getOverview.mockResolvedValue(walletOverview(500_000) as any);
    summaryApi.get.mockResolvedValue(summary({
      trial: { state: 'active', started_at: '2026-11-20T14:00:00+00:00', ends_at: '2026-12-04T14:00:00+00:00' },
      ai_orders: { new_orders_permitted: true, reason_code: 'TRIAL_ACTIVE' },
      entitlements: [ent('ai_bot', 'core'), ent('table_ordering', 'trial')],
    }));
    wrap(<WalletBillingSettings />);

    const trial = await screen.findByTestId('trial-status');
    expect(trial.getAttribute('data-kind')).toBe('active');
    expect(trial.textContent).toMatch(/ends on 4 Dec 2026/);
    expect(screen.getByText('Available after your trial')).toBeTruthy();
    expect(screen.getByTestId('wallet-note').textContent).toContain('used only for commissions on orders placed after your trial ends');
    expect(screen.queryByTestId('overview-add-funds')).toBeNull();
    expect(screen.queryByTestId('commercial-access')).toBeNull();
    expect(within(screen.getByTestId('addons')).getByText(/Add-on purchases are not open yet, so nothing is charged/)).toBeTruthy();
  });

  it('after the trial with no funds: AI orders paused with an actionable top-up for the owner', async () => {
    openRestaurant('a', 'owner', access());
    summaryApi.get.mockResolvedValue(summary());
    wrap(<WalletBillingSettings />);

    const ai = await screen.findByTestId('ai-orders-status');
    expect(ai.textContent).toContain('New WhatsApp AI orders are paused');
    expect(ai.textContent).toContain('dashboard, existing orders, inbox and billing stay available');
    expect(screen.getByTestId('overview-available').textContent).toBe('Rs. 0.00');
    await waitFor(() => expect((screen.getByTestId('overview-add-funds') as HTMLButtonElement).disabled).toBe(false));
    fireEvent.click(screen.getByTestId('overview-add-funds'));
    expect(await screen.findByText('Submit top-up')).toBeTruthy();
  });

  it('a manager sees the same status but is told only the owner can add funds', async () => {
    openRestaurant('a', 'manager', access());
    summaryApi.get.mockResolvedValue(summary());
    wrap(<WalletBillingSettings />);
    expect(await screen.findByTestId('overview-owner-only')).toBeTruthy();
    expect(screen.queryByTestId('overview-add-funds')).toBeNull();
  });

  it('grace: the countdown uses the server deadline and clock even when the device clock is wrong', async () => {
    vi.useFakeTimers({ toFake: ['Date'] });
    vi.setSystemTime(new Date('2026-12-01T17:00:00Z')); // device 5 hours fast
    openRestaurant('a', 'owner', access());
    summaryApi.get.mockResolvedValue(summary({ commercial_access: graceAccess('2026-12-03T12:00:00+00:00') as any }));
    wrap(<WalletBillingSettings />);

    const card = await screen.findByTestId('commercial-access');
    expect(card.getAttribute('data-state')).toBe('grace');
    expect(screen.getByTestId('grace-countdown').textContent).toBe('Time left: 2 days'); // 48 h on the server clock, not 43 h
    expect(screen.getByTestId('channel-web').textContent).toBe('Web ordering: open');
  });

  it('a deadline that passed while open triggers one re-read and never shows a negative countdown', async () => {
    openRestaurant('a', 'owner', access());
    summaryApi.get.mockResolvedValue(summary({ server_time: '2026-12-03T12:00:05+00:00', commercial_access: graceAccess('2026-12-03T12:00:00+00:00') as any }));
    wrap(<WalletBillingSettings />);

    expect((await screen.findByTestId('grace-countdown')).textContent).toContain('The deadline has passed');
    await waitFor(() => expect(summaryApi.get).toHaveBeenCalledTimes(2));
    await new Promise((r) => setTimeout(r, 30));
    expect(summaryApi.get).toHaveBeenCalledTimes(2);
  });

  it('paused: channels shown paused, the dashboard stays usable, and the shell banner follows the newest snapshot', async () => {
    openRestaurant('a', 'owner', access(), { commercialAccess: graceAccess() });
    summaryApi.get.mockResolvedValue(summary({ commercial_access: pausedAccess() as any }));
    wrap(<Routes><Route element={<AppShell />}><Route path="/" element={<WalletBillingSettings />} /></Route></Routes>);

    const card = await screen.findByTestId('commercial-access');
    expect(card.getAttribute('data-state')).toBe('paused');
    expect(screen.getByTestId('channel-table_qr').textContent).toBe('Table QR ordering: paused');
    await waitFor(() => expect(screen.getByTestId('commercial-access-banner').getAttribute('data-state')).toBe('paused'));
    expect(screen.getByTestId('commercial-access-banner').textContent).toContain('New table QR and web orders are paused — wallet top-up required.');
    expect(screen.getByTestId('commercial-access-banner').textContent).toContain('dashboard, existing orders and billing stay available');
    expect(screen.queryByTestId('wallet-banner')).toBeNull();
    expect(screen.getByTestId('wallet-billing')).toBeTruthy();
  });

  it('a paid add-on during a pause says it is paid but order-taking needs a top-up', async () => {
    openRestaurant('a', 'owner', access());
    summaryApi.get.mockResolvedValue(summary({
      commercial_access: pausedAccess() as any, addon_purchases_enabled: true,
      entitlements: [ent('table_ordering', 'paid_addon', { ends_at: '2027-01-01T00:00:00+00:00', addon_sku: 'qr_pro' })],
      addon_periods: [{ sku: 'qr_pro', kind: 'purchase', amount_minor: 99_900, currency: 'PKR', period_starts_at: '2026-12-01T00:00:00+00:00', period_ends_at: '2027-01-01T00:00:00+00:00', active: true }],
    }));
    wrap(<WalletBillingSettings />);

    const row = await screen.findByText(/top up your wallet to resume order-taking/);
    expect(row).toBeTruthy();
    expect(screen.getByTestId('addon-period').textContent).toContain('qr_pro: paid Rs. 999.00');
  });

  it('a negative balance is shown exactly, never styled as available money', async () => {
    openRestaurant('a', 'owner', access());
    wallet.getOverview.mockResolvedValue(walletOverview(-30_000) as any);
    summaryApi.get.mockResolvedValue(summary({ wallet: { currency: 'PKR', balance_minor: -30_000, reserved_minor: 0, available_minor: -30_000, pending_topups: 0 } }));
    wrap(<WalletBillingSettings />);

    expect((await screen.findByTestId('wallet-available')).textContent).toBe('-Rs. 300.00');
    expect(screen.getByTestId('wallet-available').className).toContain('text-rose-700');
    expect(screen.getByTestId('wallet-available-card').className).not.toContain('emerald');
    expect((await screen.findByTestId('wallet-note')).textContent).toContain('nothing is charged automatically');
  });

  it('when the snapshot cannot be loaded the wallet still works and nothing is granted or invented', async () => {
    openRestaurant('a', 'owner', access());
    summaryApi.get.mockRejectedValue(new Error('down'));
    wrap(<WalletBillingSettings />);

    expect(await screen.findByTestId('billing-overview-error')).toBeTruthy();
    expect(await screen.findByTestId('wallet-balance')).toBeTruthy();
    expect(screen.queryByTestId('commercial-access')).toBeNull();
    expect(screen.queryByTestId('trial-status')).toBeNull();
    expect(screen.queryByTestId('wallet-note')).toBeNull();
  });

  it('a late snapshot of another restaurant never lands on the one now open', async () => {
    openRestaurant('a', 'owner', access());
    let release: (s: BillingSummary) => void = () => undefined;
    summaryApi.get.mockImplementation(() => new Promise((resolve) => { release = resolve; }));
    wrap(<WalletBillingSettings />);
    await waitFor(() => expect(summaryApi.get).toHaveBeenCalled());
    useWorkspaceStore.getState().setWorkspace({ id: 'b', commercialAccess: null } as any);
    release(summary({ commercial_access: pausedAccess() as any }));
    await new Promise((r) => setTimeout(r, 20));
    expect(useWorkspaceStore.getState().currentWorkspace.commercialAccess).toBeNull();
  });
});

// ---- the shell banner and the workspace contract ------------------------------------------------------------------------

describe('the shell banner', () => {
  const shell = () => wrap(<Routes><Route element={<AppShell />}><Route path="/" element={<div>page</div>} /></Route></Routes>);

  it('keeps the original wallet banner while nothing is enforced (QR/web really are open)', () => {
    openRestaurant('a', 'owner', access(), { commercialAccess: { ...graceAccess(), enforced: false } });
    shell();
    expect(screen.getByTestId('wallet-banner').textContent).toContain('QR/Web ordering remain available');
    expect(screen.queryByTestId('commercial-access-banner')).toBeNull();
  });

  it('in an enforced grace it names the server deadline and never claims online ordering stays open', () => {
    openRestaurant('a', 'owner', access(), { commercialAccess: graceAccess('2026-12-03T12:00:00+00:00') });
    shell();
    const banner = screen.getByTestId('commercial-access-banner');
    expect(banner.textContent).toMatch(/Add wallet funds by 3 Dec 2026/);
    expect(banner.textContent).not.toContain('remain available');
    expect(screen.getByText('Add Wallet Funds').getAttribute('href')).toBe('/settings?tab=billing_usage');
  });

  it('hides the top-up link from operators and the banner from the SuperAdmin support view; weekly restaurants get none', () => {
    openRestaurant('a', 'operator', access(), { commercialAccess: pausedAccess() });
    shell();
    expect(screen.getByTestId('commercial-access-banner')).toBeTruthy();
    expect(screen.queryByText('Add Wallet Funds')).toBeNull();
    cleanup();

    openRestaurant('a', 'owner', access(), { commercialAccess: pausedAccess() });
    useWorkspaceStore.getState().setUser({ is_superadmin: true });
    localStorage.setItem('orderpilot_impersonating_from_admin', 'true');
    shell();
    expect(screen.queryByTestId('commercial-access-banner')).toBeNull();
    cleanup();
    localStorage.clear();

    openRestaurant('a', 'owner', access({ billing_mode: 'weekly', wallet_state: 'not_applicable', reason_code: 'TRIAL_EXPIRED' }), { commercialAccess: pausedAccess() });
    shell();
    expect(screen.queryByTestId('commercial-access-banner')).toBeNull();
  });

  it('maps commercial_access from /workspace and drops a malformed one', () => {
    expect(mapWorkspaceForTest({ id: 'x', commercial_access: pausedAccess() }).commercialAccess?.state).toBe('paused');
    expect(mapWorkspaceForTest({ id: 'x', commercial_access: { state: 'paused' } }).commercialAccess).toBeNull();
    expect(mapWorkspaceForTest({ id: 'x' }).commercialAccess).toBeNull();
  });
});
