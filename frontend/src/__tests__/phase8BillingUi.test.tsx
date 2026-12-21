// @vitest-environment jsdom
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { cleanup, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { MemoryRouter, Route, Routes, useLocation } from 'react-router-dom';
import { useWorkspaceStore } from '../store/workspace.store';
import { walletBillingApi, type WalletLedgerRow } from '../features/settings/api/walletBillingApi';
import { billingSummaryApi, type BillingSummary, type BillingSummaryEntitlement, type CommissionTerms } from '../features/settings/api/billingSummaryApi';
import { whatsappUsageApi, utcMonthBefore, utcMonthKey, type WhatsAppUsage } from '../features/settings/api/whatsappUsageApi';
import { USAGE_REFRESH } from '../features/settings/components/BillingWhatsAppUsage';
import { WalletBillingSettings } from '../features/settings/components/WalletBillingSettings';
import { AppShell } from '../components/layout/AppShell';
import { mapWorkspace } from '../api/workspace.api';
import { aiStatusLabel } from '../features/settings/SettingsPage';
import {
  accessView, aiOrdersView, clockOffsetMs, commissionSentence, entitlementRow, formatEstimate, formatEstimateAmount, formatInZone, formatRate,
  formatRemaining, headlineStatus, ledgerView, metaBillsLabel, monthLabel, remainingMs, trialView, walletNote,
} from '../lib/billingDisplay';
import type { AccessStatus } from '../types';

vi.mock('../features/settings/api/walletBillingApi', async (importOriginal) => {
  const actual = await importOriginal<typeof import('../features/settings/api/walletBillingApi')>();
  return { ...actual, walletBillingApi: { getOverview: vi.fn(), getTopUps: vi.fn(), getReceivingAccounts: vi.fn(), submitTopUp: vi.fn(), getTransactions: vi.fn(), getTopUpProof: vi.fn() } };
});
vi.mock('../features/settings/api/billingSummaryApi', async (importOriginal) => {
  const actual = await importOriginal<typeof import('../features/settings/api/billingSummaryApi')>();
  return { ...actual, billingSummaryApi: { get: vi.fn() } };
});
vi.mock('../features/settings/api/whatsappUsageApi', async (importOriginal) => {
  const actual = await importOriginal<typeof import('../features/settings/api/whatsappUsageApi')>();
  return { ...actual, whatsappUsageApi: { get: vi.fn() } };
});
vi.mock('../components/layout/Sidebar', () => ({ Sidebar: () => null }));
vi.mock('../components/layout/Topbar', () => ({ Topbar: () => null }));
vi.mock('../components/layout/WhatsAppReconnectBanner', () => ({ WhatsAppReconnectBanner: () => null }));
vi.mock('../features/alerts/OrderAlertCenter', () => ({ OrderAlertCenter: () => null }));
vi.mock('../hooks/useSubscription', () => ({ useSubscription: () => ({ subscription: undefined }) }));

vi.mock('../hooks/useWhatsAppConnection', () => ({ useWhatsAppConnection: () => ({ connection: connectionState.value }) }));
const connectionState: { value: any } = { value: undefined };

const wallet = vi.mocked(walletBillingApi);
const summaryApi = vi.mocked(billingSummaryApi);
const usageApi = vi.mocked(whatsappUsageApi);

/**
 * Phase 8: the PAYG billing hub (plan §9.1 — Overview, Transactions, WhatsApp usage, Premium features) DISPLAYS what Laravel
 * decided. It never grants access, never derives a rate, deadline or total, never offers an unopened purchase, and offers a
 * top-up only when the server says insufficient verified funds are the sole blocker.
 */
const ent = (feature: string, state: BillingSummaryEntitlement['state'], extra: Partial<BillingSummaryEntitlement> = {}): BillingSummaryEntitlement => ({
  feature, name: feature.replace('_', ' '), state, allowed: ['core', 'trial', 'paid_addon'].includes(state), source: 'catalog', reason_code: null, addon_sku: null, ends_at: null, ...extra,
});
const terms = (over: Partial<CommissionTerms> = {}): CommissionTerms => ({
  rate_basis_points: 500, minimum_fee_minor: null, maximum_fee_minor: null, eligible_value_components: ['items'], billable_sources: ['whatsapp_ai'],
  source: 'payg_global', effective_from: '2026-11-24T14:00:00+00:00', effective_until: null, ...over,
});

function summary(over: Partial<BillingSummary> = {}): BillingSummary {
  return {
    server_time: '2026-12-01T12:00:00+00:00', billing_model: 'payg', timezone: 'Asia/Karachi',
    trial: { state: 'ended', started_at: '2026-11-10T14:00:00+00:00', ends_at: '2026-11-24T14:00:00+00:00' },
    ai_orders: { new_orders_permitted: false, reason_code: 'PREPAID_TOP_UP_REQUIRED', top_up_resolves: true },
    commission: {
      current: terms(), after_trial: null,
      this_month: { period_start: '2026-11-30T19:00:00+00:00', period_end: '2026-12-31T19:00:00+00:00', timezone: 'Asia/Karachi', gross_minor: 12_500, refunded_minor: 2_500, net_minor: 10_000, charged_orders: 2, refunds: 1 },
    },
    commercial_access: { state: 'not_applicable', reason_code: 'LIFECYCLE_OFF', enforced: false, grace_started_at: null, grace_ends_at: null, public_ordering: { table_qr: true, web: true } },
    entitlements: [ent('ai_bot', 'core'), ent('table_ordering', 'core'), ent('broadcast', 'unavailable')],
    addon_purchases_enabled: false, addon_periods: [],
    wallet: { currency: 'PKR', balance_minor: 0, reserved_minor: 0, available_minor: 0, pending_topups: 0 },
    ...over,
  };
}
const ai = (permitted: boolean, reason: string, topUp = false) => ({ new_orders_permitted: permitted, reason_code: reason, top_up_resolves: topUp });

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

const ledgerRow = (over: Partial<WalletLedgerRow>): WalletLedgerRow => ({
  id: Math.random().toString(36).slice(2), type: 'debit', amount_minor: 2_500, balance_delta_minor: -2_500, reserved_delta_minor: -2_500, balance_after_minor: 47_500,
  currency: 'PKR', source_type: 'restaurant_order', source_id: 'o1', order_number: 'OP-1001', reference: null, reverses_transaction_id: null, reason: null,
  created_at: '2026-12-01T10:00:00+00:00', ...over,
});

const usage = (over: Partial<WhatsAppUsage> = {}): WhatsAppUsage => ({
  period: { start: '2026-12-01T00:00:00+00:00', end: '2027-01-01T00:00:00+00:00', semantics: '[start,end)' },
  numbers: [{
    phone_number_id: 'pn-1', delivered: 860, delivered_by_category: { service: 840, utility: 20 }, free: 840, free_by_reason: {}, billable: 20, billable_by_category: { utility: 20 },
    unknown_pricing: 0, conflicting_pricing: 0, failed_not_delivered: 1,
    free_service_allowance: { '2026-12': { allowance_limit: 1000, service_delivered: 840, allowance_used: 840, allowance_remaining: 160, evidence_complete: true } },
    estimated_meta_charges: { USD: '0.160000000000' }, estimated_complete: true, meta_bills: 'you_directly',
  }],
  evidence_coverage: { status: 'complete', complete: true, note: null }, charged_to_wallet: false,
  note: "Estimates from Meta's published rates", ...over,
});

function LocationProbe() {
  const location = useLocation();
  return <div data-testid="location">{location.search}</div>;
}

function wrap(ui: React.ReactElement, path = '/settings?tab=billing_usage') {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
  return render(<QueryClientProvider client={client}><MemoryRouter initialEntries={[path]}><Routes><Route path="*" element={<>{ui}<LocationProbe /></>} /></Routes></MemoryRouter></QueryClientProvider>);
}

beforeEach(() => {
  localStorage.clear();
  wallet.getOverview.mockResolvedValue(walletOverview() as any);
  wallet.getTopUps.mockResolvedValue({ data: [], meta: { current_page: 1, last_page: 1, per_page: 10, total: 0 } } as any);
  wallet.getReceivingAccounts.mockResolvedValue([{ id: 'a1', method: 'jazzcash', label: 'JazzCash', account_title: 'OrderPilot', account_number: '0300', iban: null, raast_id: null, provider_name: null, instructions: null }] as any);
  wallet.getTransactions.mockResolvedValue({ data: [], meta: { current_page: 1, last_page: 1, per_page: 20, total: 0 } });
  usageApi.get.mockResolvedValue(usage());
});
afterEach(() => { cleanup(); vi.useRealTimers(); vi.clearAllMocks(); });

// ---- pure display logic ---------------------------------------------------------------------------------------------

describe('time is read on the server clock, never promising more than the server allows', () => {
  it('rounds the remaining time down and ignores a wrong device clock', () => {
    expect(formatRemaining(59_999)).toBe('less than a minute');
    expect(formatRemaining(2 * 3_600_000 + 59 * 60_000 + 59_999)).toBe('2 hours 59 minutes');
    expect(formatRemaining(3 * 86_400_000 - 1)).toBe('2 days 23 hours');
    const received = Date.parse('2026-12-01T14:30:00Z'); // device 2.5 h fast
    const offset = clockOffsetMs('2026-12-01T12:00:00Z', received);
    expect(remainingMs('2026-12-01T14:00:00Z', offset, received)).toBe(2 * 3_600_000);
    expect(remainingMs(null, offset, received)).toBeNull();
    expect(clockOffsetMs('not a date', received)).toBe(0);
  });

  it('shows instants and months in the restaurant time zone', () => {
    expect(formatInZone('2026-12-04T14:00:00+00:00', 'Asia/Karachi')).toMatch(/4 Dec 2026.*7:00\s?(pm|PM)/);
    expect(formatInZone('2026-12-04T14:00:00+00:00', 'Not/AZone')).toMatch(/2:00\s?(pm|PM)/);
    // The Karachi month that starts at 19:00 UTC on 30 Nov is December, not November.
    expect(monthLabel('2026-11-30T19:00:00+00:00', 'Asia/Karachi')).toBe('December 2026');
  });
});

describe('the trial', () => {
  it('is active up to its last second and ended exactly at trial_ends_at', () => {
    const s = summary({ trial: { state: 'active', started_at: '2026-11-20T14:00:00+00:00', ends_at: '2026-12-04T14:00:00+00:00' } });
    const offset = clockOffsetMs(s.server_time, Date.parse('2026-12-01T12:00:00Z'));
    expect(trialView(s, offset, Date.parse('2026-12-01T12:00:00Z')).title).toBe('Free trial — 3 days 2 hours left');
    expect(trialView(s, offset, Date.parse('2026-12-04T13:59:59Z')).title).toBe('Free trial — less than a minute left');
    expect(trialView(s, offset, Date.parse('2026-12-04T14:00:00Z'))).toMatchObject({ kind: 'ended', stale: true });
    expect(headlineStatus(s, offset, Date.parse('2026-12-01T12:00:00Z')).label).toBe('14-day free trial: 3 days 2 hours left');
  });

  it('says a trial top-up is money for after the trial, and explains held, pending and negative money', () => {
    const s = summary({ trial: { state: 'active', started_at: null, ends_at: '2026-12-04T14:00:00+00:00' } });
    expect(walletNote(s, { balance_minor: 500_000, reserved_minor: 0, pending_topups: 0 })).toContain('used only for commissions on orders placed after your trial ends');
    expect(walletNote(summary(), { balance_minor: -30_000, reserved_minor: 0, pending_topups: 0 })).toContain('below zero after a reversed top-up');
    expect(walletNote(summary(), { balance_minor: 10_000, reserved_minor: 10_000, pending_topups: 1 })).toMatch(/held for open orders.*awaiting verification/);
    expect(walletNote(summary(), { balance_minor: 10_000, reserved_minor: 0, pending_topups: 0 })).toBeNull();
  });
});

describe('P1: a top-up is offered ONLY when insufficient verified funds are the sole blocker', () => {
  const view = (permitted: boolean, reason: string, topUp = false, trial: BillingSummary['trial']['state'] = 'ended') =>
    aiOrdersView(summary({ ai_orders: ai(permitted, reason, topUp), trial: { state: trial, started_at: null, ends_at: '2026-12-04T14:00:00+00:00' } }));

  it('AI on + wallet insufficient: the only top-up case', () => {
    expect(view(false, 'PREPAID_TOP_UP_REQUIRED', true)).toMatchObject({ tone: 'warn', topUp: true, title: 'New WhatsApp AI orders are paused' });
  });
  it('AI switched off by the owner + wallet insufficient: no top-up promise', () => {
    const v = view(false, 'AI_REQUESTED_DISABLED');
    expect([v.topUp, v.title]).toEqual([false, 'New WhatsApp AI orders are off']);
    expect(v.detail).toContain('switched off in your AI settings');
  });
  it('AI switched off by OrderPilot + wallet insufficient: no top-up promise', () => {
    expect(view(false, 'ADMIN_OVERRIDE_DISABLED')).toMatchObject({ topUp: false });
    expect(view(false, 'ADMIN_OVERRIDE_DISABLED').detail).toContain('adding money will not change this');
  });
  it('pricing unavailable: contact support, not a top-up', () => {
    expect(view(false, 'PRICING_UNAVAILABLE')).toMatchObject({ topUp: false, tone: 'warn' });
    expect(view(false, 'PRICING_UNAVAILABLE').detail).toContain('adding money will not fix this');
  });
  it('AI on + funded wallet, and an active trial: AI is on', () => {
    expect(view(true, 'AI_ON')).toMatchObject({ tone: 'ok', topUp: false });
    expect(view(true, 'AI_ON', false, 'active').detail).toContain('no commission');
  });
  it('a reason the dashboard does not know never becomes a top-up, nor does a stale reason without the flag', () => {
    expect(view(false, 'SOMETHING_NEW')).toMatchObject({ topUp: false });
    expect(view(false, 'PREPAID_TOP_UP_REQUIRED', false)).toMatchObject({ topUp: false });
  });
  it('the Settings badge explains unreadable pricing', () => {
    expect(aiStatusLabel('PRICING_UNAVAILABLE', false, true, true)).toBe('Paused — Commission terms unavailable, contact OrderPilot support');
  });
});

describe('commission, ledger and usage wording', () => {
  it('formats rates exactly and states the basis and per-order limits of the terms', () => {
    expect([formatRate(500), formatRate(250), formatRate(333), formatRate(0)]).toEqual(['5%', '2.5%', '3.33%', '0%']);
    const pkr = (m: number) => `Rs. ${m / 100}`;
    expect(commissionSentence(terms(), pkr)).toBe('You pay 5% on the value of the menu items after any discount (delivery is not charged), on completed orders taken by your WhatsApp AI assistant. AI costs are included.');
    expect(commissionSentence(terms({ rate_basis_points: 300, maximum_fee_minor: 7_500, eligible_value_components: ['items', 'delivery'] }), pkr))
      .toBe('You pay 3% on the value of the items and delivery after any discount (at most Rs. 75 per order), on completed orders taken by your WhatsApp AI assistant. AI costs are included.');
  });

  it('labels every kind of ledger row in plain words', () => {
    expect(ledgerView(ledgerRow({ type: 'credit', source_type: 'wallet_topup', reference: 'JC-1', balance_delta_minor: 50_000 })).label).toBe('Money added');
    expect(ledgerView(ledgerRow({ type: 'reversal', source_type: 'wallet_topup', reason: 'Bank recall' })).label).toBe('Top-up reversed');
    expect(ledgerView(ledgerRow({})).label).toBe('Commission charged');
    expect(ledgerView(ledgerRow({ type: 'reversal', reason: 'incorrect charge' }))).toMatchObject({ label: 'Refund', detail: 'Order OP-1001 — incorrect charge' });
    // Regression (found in Phase 9): the ledger's real type is reservation_adjustment, not adjustment.
    expect(ledgerView(ledgerRow({ type: 'reservation_adjustment' })).label).toBe('Money held changed');
    expect(ledgerView(ledgerRow({ type: 'reservation', amount_minor: 0 })).label).toBe('Free-trial order — no commission');
    expect(ledgerView(ledgerRow({ type: 'reservation', amount_minor: 2_500 })).label).toBe('Money held for an open order');
    expect(ledgerView(ledgerRow({ type: 'release' })).label).toBe('Money released');
    expect(ledgerView(ledgerRow({ type: 'debit', source_type: 'addon_purchase', order_number: null })).label).toBe('Add-on purchased');
  });

  it('shows Meta estimates as estimates and who Meta bills', () => {
    expect(formatEstimate({ USD: '0.160000000000' })).toBe('USD 0.16');
    expect(formatEstimate({ USD: '0.004500' })).toBe('USD 0.0045');
    expect(formatEstimate({})).toBeNull();
  });

  it('never shows a nonzero Meta estimate as zero (precision boundaries)', () => {
    expect(formatEstimateAmount('0')).toBe('0.00');
    expect(formatEstimateAmount('0.000000000000')).toBe('0.00'); // exactly zero
    expect(formatEstimateAmount('0.000001')).toBe('0.000001'); // smallest shown digit
    expect(formatEstimateAmount('0.000001999999')).toBe('0.000001'); // cut, never rounded up
    expect(formatEstimateAmount('0.000000999999')).toBe('< 0.000001'); // nonzero below 6 decimals
    expect(formatEstimateAmount('0.0000000000001')).toBe('< 0.000001');
    expect(formatEstimateAmount('0.10')).toBe('0.10');
    expect(formatEstimateAmount('0.1000004')).toBe('0.10');
    expect(formatEstimateAmount('12.5')).toBe('12.50');
    expect(formatEstimateAmount('007.123456789')).toBe('7.123456');
    expect(formatEstimateAmount('-1')).toBeNull();
    expect(formatEstimateAmount('1e-9')).toBeNull();
    expect(formatEstimate({ USD: '0.0000004' })).toBe('< USD 0.000001');
    expect(formatEstimate({ USD: '0.0000004', PKR: '1.5' })).toBe('< USD 0.000001 + PKR 1.50');
    expect([metaBillsLabel('you_directly'), metaBillsLabel('orderpilot'), metaBillsLabel('x')]).toEqual(['Recorded as billed to you (not verified)', 'Recorded as billed to OrderPilot', 'Billing not confirmed yet']);
  });
});

describe('commercial access and entitlements', () => {
  it('shows access only when enforced, with the server deadline and the exact closed channels', () => {
    expect(accessView(summary().commercial_access, 'UTC')).toBeNull();
    expect(accessView({ ...graceAccess(), enforced: false }, 'UTC')).toBeNull();
    expect(accessView(graceAccess(), 'Asia/Karachi')!.detail).toMatch(/by 3 Dec 2026.*5:00\s?(pm|PM)/);
    expect(accessView(pausedAccess(), 'UTC')!.detail).toContain('New table QR and web orders are paused');
    expect(accessView(pausedAccess({ table_qr: true, web: false }), 'UTC')!.detail).toContain('New web orders are paused');
  });

  it('labels every Phase 6 state, including paid-but-paused', () => {
    const row = (e: BillingSummaryEntitlement, enabled = false, paused = false) => entitlementRow(e, enabled, 'UTC', paused).label;
    expect(row(ent('ai_bot', 'core'))).toBe('Included');
    expect(row(ent('table_ordering', 'trial'))).toBe('Included during your free trial');
    expect(row(ent('table_ordering', 'paid_addon', { ends_at: '2027-01-01T00:00:00+00:00' }), false, true)).toMatch(/top up your wallet to resume order-taking/);
    expect(row(ent('voice_ordering', 'not_purchased'))).toBe('Add-on — purchases are not open yet');
    expect(row(ent('analytics', 'administratively_denied'))).toBe('Turned off by OrderPilot');
    expect(row(ent('broadcast', 'unavailable'))).toBe('Not available yet');
  });
});

// ---- the hub ------------------------------------------------------------------------------------------------------

describe('the billing hub', () => {
  it('is one page without tabs; the secondary pages open by link, are kept in the URL, and lead back', async () => {
    openRestaurant('a', 'owner', access());
    summaryApi.get.mockResolvedValue(summary());
    wrap(<WalletBillingSettings />);

    expect(await screen.findByTestId('wallet-card')).toBeTruthy();
    await screen.findByTestId('billing-status');
    await screen.findByTestId('commission-card');
    await screen.findByTestId('recent-activity');
    expect(screen.queryAllByRole('tab')).toHaveLength(0);
    expect(screen.queryByRole('tablist')).toBeNull();
    // The four sections, in order: status, wallet, charges, activity.
    const order = ['billing-status', 'wallet-card', 'commission-card', 'recent-activity'].map((id) => screen.getByTestId(id));
    order.slice(1).forEach((el, i) => expect(order[i].compareDocumentPosition(el) & Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy());

    fireEvent.click(screen.getByTestId('open-whatsapp-usage'));
    expect(await screen.findByTestId('billing-whatsapp-usage')).toBeTruthy();
    expect(screen.getByTestId('location').textContent).toContain('section=whatsapp');
    fireEvent.click(screen.getByTestId('billing-back'));
    expect(await screen.findByTestId('wallet-card')).toBeTruthy();
    expect(screen.getByTestId('location').textContent).not.toContain('section=');

    fireEvent.click(screen.getByRole('button', { name: 'Your features' }));
    expect(await screen.findByTestId('billing-premium-features')).toBeTruthy();
    fireEvent.click(screen.getByTestId('billing-back'));

    fireEvent.click(await screen.findByTestId('view-all-activity'));
    expect(await screen.findByTestId('billing-transactions')).toBeTruthy();
    expect(screen.getByTestId('location').textContent).toContain('section=transactions');
  });

  it('a link to a section opens it directly', async () => {
    openRestaurant('a', 'owner', access());
    summaryApi.get.mockResolvedValue(summary());
    wrap(<WalletBillingSettings />, '/billing?section=transactions');
    expect(await screen.findByTestId('billing-transactions')).toBeTruthy();
  });

  it('the page shows the exact paid rate, this month net and the balance once, from the server only', async () => {
    openRestaurant('a', 'owner', access());
    wallet.getOverview.mockResolvedValue(walletOverview(45_000) as any);
    summaryApi.get.mockResolvedValue(summary({ wallet: { currency: 'PKR', balance_minor: 45_000, reserved_minor: 0, available_minor: 45_000, pending_topups: 0 }, ai_orders: ai(true, 'AI_ON') }));
    wrap(<WalletBillingSettings />);

    expect((await screen.findByTestId('wallet-available')).textContent).toBe('Rs. 450.00');
    expect(screen.getAllByText('Rs. 450.00')).toHaveLength(1); // the balance is not repeated in a second card
    expect(screen.queryByTestId('wallet-held')).toBeNull();     // nothing is held, so nothing about holds is shown
    expect(await screen.findByTestId('commission-rate')).toBeTruthy();
    expect(screen.getByTestId('commission-rate').textContent).toBe('5%');
    expect(screen.queryByTestId('commission-trial-rate')).toBeNull();   // no trial block after the trial
    expect(screen.queryByTestId('billing-summary-strip')).toBeNull();
    // A healthy account has no warning card; the AI-orders state is one quiet line.
    expect(screen.queryByTestId('overview-add-funds')).toBeNull();
    const month = screen.getByTestId('commission-month-summary');
    expect(within(month).getByText(/December 2026/)).toBeTruthy();
    expect([within(month).getByTestId('month-gross-summary').textContent, within(month).getByTestId('month-refunded-summary').textContent, within(month).getByTestId('month-net-summary').textContent]).toEqual(['Rs. 125.00', 'Rs. 25.00', 'Rs. 100.00']);
  });

  it('during the trial it shows zero commission now, the paid terms from the exact trial end, and funds saved for after the trial', async () => {
    openRestaurant('a', 'owner', access({ trial_state: 'active', reason_code: 'TRIAL_ACTIVE', new_ai_orders_permitted: true }));
    wallet.getOverview.mockResolvedValue(walletOverview(500_000) as any);
    summaryApi.get.mockResolvedValue(summary({
      trial: { state: 'active', started_at: '2026-11-20T14:00:00+00:00', ends_at: '2026-12-04T14:00:00+00:00' },
      ai_orders: ai(true, 'AI_ON'),
      commission: { ...summary().commission!, current: terms({ rate_basis_points: 0, source: 'payg_trial' }), after_trial: terms() },
    }));
    wrap(<WalletBillingSettings />);

    const trialCard = await screen.findByTestId('trial-status');
    expect(trialCard.textContent).toMatch(/Ends 4 Dec 2026/);
    expect(within(trialCard).getByTestId('trial-left').textContent).toMatch(/left$/);
    expect(within(trialCard).getByRole('progressbar')).toBeTruthy();                      // both dates came from the server
    expect(screen.getByTestId('trial-promise').textContent).toBe('No commission is charged on orders placed during your free trial.');
    expect(screen.getByTestId('wallet-balance-caption').textContent).toBe('Saved for after your free trial.');
    expect(screen.getByTestId('commission-trial-rate').textContent).toBe('0%');
    expect(screen.getByTestId('commission-trial').textContent).toMatch(/No commission on orders placed before 4 Dec 2026/);
    expect(screen.getByTestId('commission-rate').textContent).toBe('5%');
    expect(screen.getByTestId('wallet-available').textContent).toBe('Rs. 5,000.00');
    expect(screen.queryByText('Available after your trial')).toBeNull();
    expect(screen.queryByTestId('overview-add-funds')).toBeNull();
  });

  it('the balance caption follows the trial: saved for after the trial, then available now', async () => {
    openRestaurant('a', 'owner', access({ trial_state: 'active', reason_code: 'TRIAL_ACTIVE', new_ai_orders_permitted: true }));
    wallet.getOverview.mockResolvedValue(walletOverview(500_000) as any);
    summaryApi.get.mockResolvedValue(summary({ trial: { state: 'active', started_at: '2026-11-20T14:00:00+00:00', ends_at: '2026-12-04T14:00:00+00:00' }, ai_orders: ai(true, 'AI_ON') }));
    wrap(<WalletBillingSettings />);
    await waitFor(() => expect(screen.getByTestId('wallet-balance-caption').textContent).toBe('Saved for after your free trial.'));
    cleanup();
    summaryApi.get.mockResolvedValue(summary({ ai_orders: ai(true, 'AI_ON') }));
    wrap(<WalletBillingSettings />);
    await waitFor(() => expect(screen.getByTestId('wallet-balance-caption').textContent).toBe('Available for WhatsApp AI order commissions.'));
  });

  it('"How charges work" starts collapsed and the charges card sits in its own self-start grid cell', async () => {
    openRestaurant('a', 'owner', access());
    summaryApi.get.mockResolvedValue(summary({ ai_orders: ai(true, 'AI_ON') }));
    wrap(<WalletBillingSettings />);
    const details = await screen.findByTestId('how-charges-work');
    expect((details as HTMLDetailsElement).open).toBe(false);
    expect(screen.getByTestId('commission-card').parentElement!.className).toContain('lg:self-start');
  });

  it('P1: during the trial the post-trial block shows the PAID rate from after the trial, never the trial 0%', async () => {
    openRestaurant('a', 'owner', access({ trial_state: 'active', reason_code: 'TRIAL_ACTIVE', new_ai_orders_permitted: true }));
    summaryApi.get.mockResolvedValue(summary({
      trial: { state: 'active', started_at: '2026-11-20T14:00:00+00:00', ends_at: '2026-12-04T14:00:00+00:00' }, ai_orders: ai(true, 'AI_ON'),
      commission: { ...summary().commission!, current: terms({ rate_basis_points: 0, source: 'payg_trial' }), after_trial: terms({ rate_basis_points: 300 }) },
    }));
    wrap(<WalletBillingSettings />);
    expect((await screen.findByTestId('commission-rate')).textContent).toBe('3%');
    expect(screen.getByText('After your trial')).toBeTruthy();
    expect(screen.getByTestId('commission-sentence').textContent).toContain('You pay 3%');
  });

  it('P1: a valid 0% trial with UNREADABLE paid terms says the rate is unavailable, never 0%', async () => {
    openRestaurant('a', 'owner', access({ trial_state: 'active', reason_code: 'TRIAL_ACTIVE', new_ai_orders_permitted: true }));
    summaryApi.get.mockResolvedValue(summary({
      trial: { state: 'active', started_at: '2026-11-20T14:00:00+00:00', ends_at: '2026-12-04T14:00:00+00:00' }, ai_orders: ai(true, 'AI_ON'),
      commission: { ...summary().commission!, current: terms({ rate_basis_points: 0, source: 'payg_trial' }), after_trial: null },
    }));
    wrap(<WalletBillingSettings />);
    expect((await screen.findByTestId('commission-trial')).textContent).toMatch(/before 4 Dec 2026/);
    expect(screen.getByTestId('commission-paid-unavailable').textContent).toContain('Please contact OrderPilot support');
    expect(screen.queryByTestId('commission-rate')).toBeNull();                       // no post-trial rate at all
    expect(screen.getByTestId('commission-trial-rate').textContent).toBe('0%'); // the trial's own 0% is labelled as the trial
    expect(screen.getByText('After your trial').closest('div')!.textContent).not.toMatch(/0%/);
  });

  it('P1: an active trial whose current terms are also unreadable still never shows a rate', async () => {
    openRestaurant('a', 'owner', access({ trial_state: 'active', reason_code: 'TRIAL_ACTIVE', new_ai_orders_permitted: true }));
    summaryApi.get.mockResolvedValue(summary({
      trial: { state: 'active', started_at: '2026-11-20T14:00:00+00:00', ends_at: '2026-12-04T14:00:00+00:00' }, ai_orders: ai(true, 'AI_ON'),
      commission: { ...summary().commission!, current: null, after_trial: null },
    }));
    wrap(<WalletBillingSettings />);
    expect((await screen.findByTestId('commission-paid-unavailable'))).toBeTruthy();
    expect(screen.queryByTestId('commission-rate')).toBeNull();
  });

  it('unreadable commission terms show no rate at all', async () => {
    openRestaurant('a', 'owner', access());
    summaryApi.get.mockResolvedValue(summary({ ai_orders: ai(false, 'PRICING_UNAVAILABLE'), commission: { ...summary().commission!, current: null } }));
    wrap(<WalletBillingSettings />);
    expect(await screen.findByTestId('commission-terms-unavailable')).toBeTruthy();
    expect(screen.queryByTestId('commission-rate')).toBeNull();
    expect(screen.queryByTestId('overview-add-funds')).toBeNull();
  });

  it.each([
    ['AI switched off by the owner', ai(false, 'AI_REQUESTED_DISABLED')],
    ['AI switched off by OrderPilot', ai(false, 'ADMIN_OVERRIDE_DISABLED')],
    ['pricing unavailable', ai(false, 'PRICING_UNAVAILABLE')],
  ])('%s with an empty wallet: no top-up action, no top-up promise', async (_name, aiOrders) => {
    openRestaurant('a', 'owner', access());
    summaryApi.get.mockResolvedValue(summary({ ai_orders: aiOrders }));
    wrap(<WalletBillingSettings />);
    const card = await screen.findByTestId('ai-orders-status');
    expect(card.textContent).not.toMatch(/resume new AI orders automatically|Add money to resume/);
    expect(screen.queryByTestId('overview-add-funds')).toBeNull();
  });

  it('AI on with an empty wallet: AI paused with an actionable top-up for the owner', async () => {
    openRestaurant('a', 'owner', access());
    summaryApi.get.mockResolvedValue(summary());
    wrap(<WalletBillingSettings />);
    expect((await screen.findByTestId('ai-orders-status')).textContent).toContain("Your wallet cannot cover a new order commission. Add money to resume new AI orders");
    await waitFor(() => expect((screen.getByTestId('overview-add-funds') as HTMLButtonElement).disabled).toBe(false));
    fireEvent.click(screen.getByTestId('overview-add-funds'));
    expect(await screen.findByRole('dialog')).toBeTruthy();
    expect(screen.getByTestId('add-money-step-1')).toBeTruthy();
    expect(screen.getByTestId('wallet-balance-caption').textContent).toBe('Not enough to cover a new order commission.');
  });

  it('a manager sees everything read-only and is told only the owner can add money', async () => {
    openRestaurant('a', 'manager', access());
    summaryApi.get.mockResolvedValue(summary());
    wrap(<WalletBillingSettings />);
    expect(await screen.findByTestId('overview-owner-only')).toBeTruthy();
    expect(screen.queryByTestId('overview-add-funds')).toBeNull();
    expect(screen.queryByRole('button', { name: 'Add money' })).toBeNull();
  });

  it('grace: countdown on the server clock even when the device clock is wrong; a passed deadline re-reads once', async () => {
    vi.useFakeTimers({ toFake: ['Date'] });
    vi.setSystemTime(new Date('2026-12-01T17:00:00Z')); // device 5 h fast
    openRestaurant('a', 'owner', access());
    summaryApi.get.mockResolvedValue(summary({ commercial_access: graceAccess('2026-12-03T12:00:00+00:00') as any }));
    wrap(<WalletBillingSettings />);
    expect((await screen.findByTestId('grace-countdown')).textContent).toBe('Time left: 2 days');
    cleanup();
    vi.useRealTimers();
    vi.clearAllMocks();
    summaryApi.get.mockResolvedValue(summary({ server_time: '2026-12-03T12:00:05+00:00', commercial_access: graceAccess('2026-12-03T12:00:00+00:00') as any }));
    wallet.getOverview.mockResolvedValue(walletOverview() as any);
    wallet.getReceivingAccounts.mockResolvedValue([] as any);
    usageApi.get.mockResolvedValue(usage());
    wrap(<WalletBillingSettings />);
    expect((await screen.findByTestId('grace-countdown')).textContent).toContain('The deadline has passed');
    await waitFor(() => expect(summaryApi.get).toHaveBeenCalledTimes(2));
    await new Promise((r) => setTimeout(r, 30));
    expect(summaryApi.get).toHaveBeenCalledTimes(2);
  });

  it('paused: channels paused, the shell banner follows the newest snapshot, the dashboard stays usable', async () => {
    openRestaurant('a', 'owner', access(), { commercialAccess: graceAccess() });
    summaryApi.get.mockResolvedValue(summary({ commercial_access: pausedAccess() as any }));
    wrap(<Routes><Route element={<AppShell />}><Route path="*" element={<WalletBillingSettings />} /></Route></Routes>);
    expect((await screen.findByTestId('commercial-access')).getAttribute('data-state')).toBe('paused');
    await waitFor(() => expect(screen.getByTestId('commercial-access-banner').getAttribute('data-state')).toBe('paused'));
    expect(screen.getByTestId('commercial-access-banner').textContent).toContain('New table QR and web orders are paused — wallet top-up required.');
  });

  it('a negative balance is shown exactly, never styled as available money', async () => {
    openRestaurant('a', 'owner', access());
    wallet.getOverview.mockResolvedValue(walletOverview(-30_000) as any);
    summaryApi.get.mockResolvedValue(summary({ wallet: { currency: 'PKR', balance_minor: -30_000, reserved_minor: 0, available_minor: -30_000, pending_topups: 0 } }));
    wrap(<WalletBillingSettings />);
    expect((await screen.findByTestId('wallet-available')).textContent).toBe('-Rs. 300.00');
    expect(screen.getByTestId('wallet-card').getAttribute('data-state')).toBe('negative');
    expect(screen.getByTestId('wallet-card').className).toContain('from-rose');
    expect(screen.getByTestId('wallet-card').className).not.toContain('16A34A');      // never the green "money available" look
    expect(screen.getByTestId('wallet-negative').textContent).toContain('below zero after a reversed top-up');
  });

  it('when the snapshot cannot be loaded the wallet still works and nothing is granted or invented', async () => {
    openRestaurant('a', 'owner', access());
    summaryApi.get.mockRejectedValue(new Error('down'));
    wrap(<WalletBillingSettings />);
    expect(await screen.findByTestId('billing-overview-error')).toBeTruthy();
    expect(await screen.findByTestId('wallet-available')).toBeTruthy();
    expect(screen.queryByTestId('billing-summary-strip')).toBeNull();
    expect(screen.queryByTestId('commercial-access')).toBeNull();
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

describe('Transactions', () => {
  const open = async (path = '/settings?tab=billing_usage&section=transactions') => {
    openRestaurant('a', 'owner', access());
    summaryApi.get.mockResolvedValue(summary());
    wrap(<WalletBillingSettings />, path);
    return screen.findByTestId('billing-transactions');
  };

  it('lists every kind of wallet entry with signed amounts and the balance after', async () => {
    wallet.getTransactions.mockResolvedValue({
      data: [
        ledgerRow({ type: 'reversal', balance_delta_minor: 2_500, reserved_delta_minor: 0, balance_after_minor: 50_000, reason: 'incorrect charge' }),
        ledgerRow({}),
        ledgerRow({ type: 'reservation', amount_minor: 2_500, balance_delta_minor: 0, reserved_delta_minor: 2_500, balance_after_minor: 50_000 }),
        ledgerRow({ type: 'credit', source_type: 'wallet_topup', order_number: null, reference: 'JC-77', balance_delta_minor: 50_000, reserved_delta_minor: 0, balance_after_minor: 50_000 }),
      ],
      meta: { current_page: 1, last_page: 1, per_page: 20, total: 4 },
    });
    await open();
    const rows = await screen.findAllByTestId('ledger-row');
    expect(rows.map((r) => r.querySelector('p')?.textContent)).toEqual(['Refund', 'Commission charged', 'Money held for an open order', 'Money added']);
    expect(rows.map((r) => within(r).getByTestId('ledger-amount').textContent)).toEqual(['+Rs. 25.00', '-Rs. 25.00', 'Held Rs. 25.00', '+Rs. 500.00']);
    expect(rows[3].textContent).toContain('Reference JC-77');
    expect(rows[0].textContent).toContain('Balance after Rs. 500.00');
  });

  it('offers only the filters a restaurant needs: held money is in All, Add-ons only when add-ons exist', async () => {
    await open();
    await screen.findByRole('button', { name: 'Charges & refunds' });
    const names = () => screen.getAllByRole('button', { pressed: undefined as any }).map((b) => b.textContent);
    expect(screen.queryByRole('button', { name: 'Held for orders' })).toBeNull();
    expect(screen.queryByRole('button', { name: 'Add-ons' })).toBeNull();
    expect(names()).toEqual(expect.arrayContaining(['All', 'Money added', 'Charges & refunds', 'Top-up requests']));
    cleanup();
    openRestaurant('a', 'owner', access());
    summaryApi.get.mockResolvedValue(summary({ addon_purchases_enabled: true }));
    wrap(<WalletBillingSettings />, '/billing?section=transactions');
    expect(await screen.findByRole('button', { name: 'Add-ons' })).toBeTruthy();
  });

  it('filters by kind on the server and pages through results', async () => {
    wallet.getTransactions.mockResolvedValue({ data: [ledgerRow({})], meta: { current_page: 1, last_page: 3, per_page: 20, total: 41 } });
    await open();
    await screen.findAllByTestId('ledger-row');
    expect(wallet.getTransactions).toHaveBeenLastCalledWith(1, 'all');
    fireEvent.click(screen.getByRole('button', { name: 'Next' }));
    await waitFor(() => expect(wallet.getTransactions).toHaveBeenLastCalledWith(2, 'all'));
    fireEvent.click(screen.getByRole('button', { name: 'Charges & refunds' }));
    await waitFor(() => expect(wallet.getTransactions).toHaveBeenLastCalledWith(1, 'commissions'));
    expect(screen.getByRole('button', { name: 'Charges & refunds' }).getAttribute('aria-pressed')).toBe('true');
  });

  it('has honest empty and error states', async () => {
    await open();
    expect(await screen.findByTestId('ledger-empty')).toBeTruthy();
    cleanup();
    wallet.getTransactions.mockRejectedValue(new Error('down'));
    await open();
    expect(await screen.findByTestId('ledger-error')).toBeTruthy();
  });

  it('offers a proof only when one is recorded, opens it through the authorized endpoint, and says when it is unavailable', async () => {
    wallet.getTopUps.mockResolvedValue({
      data: [
        { id: 't1', amount_minor: 100_000, currency: 'PKR', payment_method: 'jazzcash', reference: 'JC-1', status: 'pending_verification', notes: null, submitted_at: null, verified_at: null, rejected_at: null, rejection_reason: null, reversed_at: null, reversal_reason: null, has_proof: true },
        { id: 't2', amount_minor: 100_000, currency: 'PKR', payment_method: 'jazzcash', reference: 'JC-2', status: 'verified', notes: null, submitted_at: null, verified_at: null, rejected_at: null, rejection_reason: null, reversed_at: null, reversal_reason: null, has_proof: false },
      ],
      meta: { current_page: 1, last_page: 1, per_page: 10, total: 2 },
    } as any);
    const openSpy = vi.spyOn(window, 'open').mockReturnValue({} as Window);
    (URL as any).createObjectURL = vi.fn(() => 'blob:proof');
    (URL as any).revokeObjectURL = vi.fn();
    wallet.getTopUpProof.mockResolvedValueOnce(new Blob(['x'])).mockRejectedValueOnce(new Error('404'));
    await open();
    fireEvent.click(await screen.findByRole('button', { name: 'Top-up requests' }));
    const rows = await screen.findAllByTestId('topup-row');
    expect(rows).toHaveLength(2);
    expect(within(rows[1]).queryByRole('button', { name: /View proof/ })).toBeNull();
    fireEvent.click(within(rows[0]).getByRole('button', { name: 'View proof for top-up JC-1' }));
    await waitFor(() => expect(openSpy).toHaveBeenCalledWith('blob:proof', '_blank', 'noopener'));
    expect(wallet.getTopUpProof).toHaveBeenCalledWith('t1');
    fireEvent.click(within(rows[0]).getByRole('button', { name: 'View proof for top-up JC-1' }));
    expect(await within(rows[0]).findByTestId('proof-unavailable')).toBeTruthy();
  });
});

describe('WhatsApp usage', () => {
  // Meta's allowance, charges and payment card belong to a Meta Cloud connection; these tests describe that case.
  beforeEach(() => { connectionState.value = { status: 'connected', transport: 'meta_cloud', metaPhoneNumberId: 'pn-1' }; });

  const open = async () => {
    openRestaurant('a', 'owner', access());
    summaryApi.get.mockResolvedValue(summary());
    wrap(<WalletBillingSettings />, '/settings?tab=billing_usage&section=whatsapp');
    return screen.findByTestId('billing-whatsapp-usage');
  };

  it('shows the free allowance used and left, billed messages, the estimate as an estimate and who Meta bills; never a wallet charge', async () => {
    await open();
    const number = await screen.findByTestId('usage-number');
    expect(within(number).getByTestId('allowance').textContent).toBe('840');
    expect(within(number).getByTestId('allowance-remaining').textContent).toBe('160 of 1,000 left');      // straight from the server
    expect(within(number).getByRole('progressbar').getAttribute('aria-valuenow')).toBe('840');
    expect(number.textContent).toContain('The limit is set by Meta');
    expect(screen.getByTestId('usage-disclaimer').textContent).toContain('UTC calendar months');   // the period is labelled for what it is
    expect(within(number).getByTestId('delivered-by-category').textContent).toContain('20');
    expect(within(number).getByTestId('billable').textContent).toBe('20');
    expect(within(number).getByTestId('estimate').textContent).toBe('≈ USD 0.16 (estimate)');
    expect(within(number).getByTestId('meta-bills').textContent).toBe('Meta bills your own Messaging account for this number.');
    expect(screen.getByTestId('usage-disclaimer').textContent).toContain("Meta's own invoice is the final amount");
    expect(screen.getByTestId('usage-disclaimer').textContent).toContain('separate from OrderPilot commission');
    expect(screen.getByTestId('usage-disclaimer').textContent).toContain('nothing here is charged to your OrderPilot wallet');
  });

  it('asks the SERVER for its current month (no device-clock period), and pins last month from the server period', async () => {
    vi.useFakeTimers({ toFake: ['Date'] });
    vi.setSystemTime(new Date('2027-01-04T09:00:00Z')); // device clock 4 days into January; the server is still in December
    await open();
    await screen.findByTestId('usage-number');
    expect(usageApi.get).toHaveBeenCalledWith(); // no period: the server picks its own UTC month
    expect(usageApi.get.mock.calls.every((c) => c.length === 0)).toBe(true);
    expect(screen.getByText('December 2026')).toBeTruthy(); // from the server period, not the device
    expect(within(screen.getByTestId('usage-number')).getByTestId('allowance').textContent).toBe('840');
    fireEvent.click(screen.getByRole('button', { name: 'Last month' }));
    await waitFor(() => expect(usageApi.get).toHaveBeenCalledWith({ start: '2026-11-01T00:00:00.000Z', end: '2026-12-01T00:00:00.000Z', key: '2026-11' }));
  });

  it('follows the server across a UTC month change while open, but a chosen earlier month stays put', async () => {
    // Server: 23:59:30 UTC on 31 Dec. The device clock is 3 days wrong (behind); only elapsed time is taken from it.
    // The refresh timer is off here: this test counts exactly the reads caused by the month change.
    const refresh = USAGE_REFRESH.intervalMs;
    USAGE_REFRESH.intervalMs = 0;
    vi.useFakeTimers({ toFake: ['Date', 'setInterval', 'clearInterval'] });
    vi.setSystemTime(new Date('2026-12-28T23:59:30Z'));
    summaryApi.get.mockResolvedValue(summary({ server_time: '2026-12-31T23:59:30+00:00' }));
    usageApi.get.mockImplementation(async (period?: { start: string; end: string }) => (period
      ? usage({ period: { start: period.start, end: period.end, semantics: '[start,end)' } })
      : usage()));
    openRestaurant('a', 'owner', access());
    wrap(<WalletBillingSettings />, '/settings?tab=billing_usage&section=whatsapp');
    await vi.waitFor(() => expect(screen.getByTestId('usage-number')).toBeTruthy());
    const currentCalls = () => usageApi.get.mock.calls.filter((c) => c.length === 0).length;
    expect(currentCalls()).toBe(1);

    // 30 s later the server clock passes 1 Jan 00:00 UTC (the device still says 28 Dec): the current month is re-read once.
    vi.advanceTimersByTime(30_000);
    await vi.waitFor(() => expect(currentCalls()).toBe(2));
    vi.advanceTimersByTime(30_000);
    await Promise.resolve();
    expect(currentCalls()).toBe(2);

    // A month the owner chose stays that month: November remains November.
    fireEvent.click(screen.getByRole('button', { name: 'Last month' }));
    await vi.waitFor(() => expect(screen.getByText('November 2026')).toBeTruthy());
    const pinnedCalls = usageApi.get.mock.calls.filter((c) => c.length === 1);
    expect(pinnedCalls.every(([period]) => (period as unknown as { key: string }).key === '2026-11')).toBe(true);
    USAGE_REFRESH.intervalMs = refresh;
  });

  it('re-reads the figures every 10 seconds while the screen is open, so new replies appear without a refresh', async () => {
    expect(USAGE_REFRESH.intervalMs).toBe(10_000);
    vi.useFakeTimers({ toFake: ['setInterval', 'clearInterval', 'setTimeout', 'clearTimeout'] });
    usageApi.get.mockResolvedValue(usage());
    openRestaurant('a', 'owner', access());
    wrap(<WalletBillingSettings />, '/settings?tab=billing_usage&section=whatsapp');
    await vi.waitFor(() => expect(screen.getByTestId('usage-number')).toBeTruthy());
    const reads = () => usageApi.get.mock.calls.filter((c) => c.length === 0).length;
    const before = reads();
    await vi.advanceTimersByTimeAsync(11_000);
    expect(reads()).toBeGreaterThan(before);
    const afterFirst = reads();
    await vi.advanceTimersByTimeAsync(10_000);
    expect(reads()).toBeGreaterThan(afterFirst);   // and again on the next tick
  });

  it('shows when the last delivery report from Meta arrived, or says plainly that none has', async () => {
    const withReports = (reports: { last_received_at: string | null; last_hour: number }) =>
      usage({ numbers: [{ ...usage().numbers[0], delivery_reports: reports, sent_by_orderpilot: 9 }] });
    usageApi.get.mockResolvedValue(withReports({ last_received_at: new Date(Date.now() - 4 * 60_000).toISOString(), last_hour: 7 }));
    await open();
    expect((await screen.findByTestId('delivery-reports')).textContent).toContain('Last delivery report from Meta: 4 minutes ago (7 in the last hour)');
    expect(screen.getByTestId('delivery-reports').textContent).toContain('OrderPilot has sent 9 replies from this number this month');
    cleanup();
    usageApi.get.mockResolvedValue(withReports({ last_received_at: null, last_hour: 0 }));
    await open();
    expect((await screen.findByTestId('delivery-reports')).textContent).toContain('No delivery report from Meta has reached OrderPilot yet');
  });

  it('month helpers are exact at UTC boundaries', () => {
    expect(utcMonthKey('2026-12-31T23:59:59Z')).toBe('2026-12');
    expect(utcMonthKey('2027-01-01T00:00:00Z')).toBe('2027-01');
    expect(utcMonthKey('2026-12-31T23:30:00-05:00')).toBe('2027-01'); // 04:30 UTC on 1 Jan
    expect(utcMonthBefore('2027-01-01T00:00:00Z')).toEqual({ start: '2026-12-01T00:00:00.000Z', end: '2027-01-01T00:00:00.000Z', key: '2026-12' });
    expect(utcMonthBefore('2026-03-01T00:00:00Z')).toEqual({ start: '2026-02-01T00:00:00.000Z', end: '2026-03-01T00:00:00.000Z', key: '2026-02' });
  });

  it('says when figures are incomplete or unpriced, never as zero, and handles empty and error states', async () => {
    usageApi.get.mockResolvedValue(usage({
      evidence_coverage: { status: 'period_in_progress', complete: false, note: 'Figures change until the month ends.' },
      numbers: [{ ...usage().numbers[0], estimated_meta_charges: {}, estimated_complete: false, meta_bills: 'not_confirmed', unknown_pricing: 3 }],
    }));
    await open();
    await screen.findByTestId('usage-number');
    expect(screen.queryByTestId('usage-coverage')).toBeNull();          // the running month needs no warning banner
    expect(screen.getByTestId('estimate').textContent).toBe('Not priced yet');   // billed but unpriced: never shown as zero
    expect(screen.getByText(/3 delivered messages without clear pricing/)).toBeTruthy();
    cleanup();
    usageApi.get.mockResolvedValue(usage({ numbers: [] }));
    await open();
    expect(await screen.findByTestId('usage-empty')).toBeTruthy();
    cleanup();
    // No numbers AND incomplete evidence (for example Meta capture off): never "no messages were recorded", never a confirmed zero.
    usageApi.get.mockResolvedValue(usage({ numbers: [], evidence_coverage: { status: 'period_in_progress', complete: false, note: 'Figures change until the month ends.' } }));
    await open();
    expect((await screen.findByTestId('usage-unconfirmed')).textContent).toContain('not a final zero');
    expect(screen.queryByTestId('usage-empty')).toBeNull();
    cleanup();
    usageApi.get.mockResolvedValue(usage({ numbers: [], evidence_coverage: { status: 'capture_disabled', complete: false, note: 'Meta billing capture is off, so usage cannot be complete.' } }));
    await open();
    expect((await screen.findByTestId('usage-unavailable')).textContent).toContain('Usage unavailable');
    expect(screen.queryByTestId('usage-empty')).toBeNull();
    expect(screen.getByTestId('usage-coverage').textContent).toContain('not counting WhatsApp messages right now');
    expect(screen.getByTestId('usage-coverage').textContent).toContain('this is not a zero');
    cleanup();
    usageApi.get.mockRejectedValue(new Error('down'));
    await open();
    expect(await screen.findByTestId('usage-error')).toBeTruthy();
  });
});

describe('Premium features', () => {
  it('shows canonical states, bought periods and explanations, and offers nothing to buy', async () => {
    openRestaurant('a', 'owner', access());
    summaryApi.get.mockResolvedValue(summary({
      commercial_access: pausedAccess() as any, addon_purchases_enabled: true,
      entitlements: [ent('ai_bot', 'core'), ent('table_ordering', 'paid_addon', { ends_at: '2027-01-01T00:00:00+00:00', addon_sku: 'qr_pro' }), ent('voice_ordering', 'not_purchased'), ent('broadcast', 'unavailable')],
      addon_periods: [{ sku: 'qr_pro', kind: 'purchase', amount_minor: 99_900, currency: 'PKR', period_starts_at: '2026-12-01T00:00:00+00:00', period_ends_at: '2027-01-01T00:00:00+00:00', active: true }],
    }));
    wrap(<WalletBillingSettings />, '/settings?tab=billing_usage&section=features');
    const panel = await screen.findByTestId('billing-premium-features');
    expect(within(panel).getByText(/top up your wallet to resume order-taking/)).toBeTruthy();
    expect(within(panel).getByText('Add-on — not purchased')).toBeTruthy();
    expect(within(panel).getByTestId('addon-period').textContent).toContain('qr_pro: paid Rs. 999.00');
    expect(within(panel).getByTestId('feature-explanations')).toBeTruthy();
    expect(within(panel).queryByRole('button', { name: /buy|unlock|purchase|subscribe/i })).toBeNull();
  });

  it('groups features by what they really are, never invents a price or a purchase action, and keeps unavailable ones out of the way', async () => {
    openRestaurant('a', 'owner', access());
    summaryApi.get.mockResolvedValue(summary({
      entitlements: [
        ent('ai_bot', 'core'), ent('meta_cloud_api', 'core', { name: 'WhatsApp Cloud API (Meta) connection' }), ent('table_ordering', 'trial'),
        ent('analytics', 'administratively_denied'), ent('voice_ordering', 'not_purchased'), ent('broadcast', 'unavailable'),
      ],
    }));
    connectionState.value = { status: 'disconnected', transport: 'meta_cloud' };
    wrap(<WalletBillingSettings />, '/billing?section=features');
    const panel = await screen.findByTestId('billing-premium-features');
    expect(within(within(panel).getByTestId('entitlements')).getAllByTestId('entitlement-row').map((r) => r.getAttribute('data-feature'))).toEqual(['ai_bot', 'meta_cloud_api']);
    // included in the plan is not the same as connected
    expect(within(panel).getByTestId('connection-note').textContent).toBe('Included in your plan. Your Meta WhatsApp account is not connected yet.');
    expect(within(panel).getByTestId('trial-features').textContent).toContain('Included during your free trial');
    expect(within(panel).getByTestId('denied-features').textContent).toContain('Turned off by OrderPilot');
    expect(within(panel).queryByTestId('addons')).toBeNull();                                   // nothing bought: no add-on card
    const other = within(panel).getByTestId('other-features');
    expect(other.tagName).toBe('DETAILS');                                                      // collapsed: not promoted
    expect(within(other).getByTestId('not-bought-features').textContent).toContain('Purchases are not open yet, so nothing is charged');
    expect(within(other).getByTestId('unavailable-features').textContent).toContain('Not available yet. Never charged.');
    expect(panel.textContent).not.toMatch(/Rs\. \d|per month|\/month/i);                          // no invented price
    expect(within(panel).queryByRole('button', { name: /buy|unlock|purchase|subscribe/i })).toBeNull();
    cleanup();
    connectionState.value = { status: 'connected', transport: 'meta_cloud' };
    wrap(<WalletBillingSettings />, '/billing?section=features');
    expect((await screen.findByTestId('connection-note')).textContent).toBe('Your Meta WhatsApp account is connected.');
  });

  it('says so plainly when there is nothing to show', async () => {
    openRestaurant('a', 'owner', access());
    summaryApi.get.mockResolvedValue(summary({ entitlements: [] }));
    wrap(<WalletBillingSettings />, '/billing?section=features');
    expect(await screen.findByTestId('features-none')).toBeTruthy();
  });
});

describe('the shell banner and the workspace contract', () => {
  const shell = () => wrap(<Routes><Route element={<AppShell />}><Route path="*" element={<div>page</div>} /></Route></Routes>);

  it('P1: AI switched off by OrderPilot or unreadable pricing with an empty wallet never shows the top-up banner', () => {
    for (const reason of ['ADMIN_OVERRIDE_DISABLED', 'PRICING_UNAVAILABLE', 'ACCOUNT_NOT_OPERATIONAL', 'AI_REQUESTED_DISABLED']) {
      openRestaurant('a', 'owner', access(), { aiDisabledReason: reason });
      const view = shell();
      expect(screen.queryByTestId('wallet-banner')).toBeNull();
      view.unmount();
    }
    openRestaurant('a', 'owner', access(), { aiDisabledReason: 'PREPAID_TOP_UP_REQUIRED' });
    shell();
    expect(screen.getByTestId('wallet-banner').textContent).toContain('QR/Web ordering remain available');
  });

  it('in an enforced grace it names the server deadline; operators get no top-up link; weekly restaurants get none', () => {
    openRestaurant('a', 'owner', access(), { commercialAccess: graceAccess('2026-12-03T12:00:00+00:00') });
    shell();
    expect(screen.getByTestId('commercial-access-banner').textContent).toMatch(/Add wallet funds by 3 Dec 2026/);
    cleanup();
    openRestaurant('a', 'operator', access(), { commercialAccess: pausedAccess() });
    shell();
    expect(screen.queryByText('Add Wallet Funds')).toBeNull();
    cleanup();
    openRestaurant('a', 'owner', access({ billing_mode: 'weekly', wallet_state: 'not_applicable', reason_code: 'TRIAL_EXPIRED' }), { commercialAccess: pausedAccess() });
    shell();
    expect(screen.queryByTestId('commercial-access-banner')).toBeNull();
  });

  it('maps commercial_access from /workspace and drops a malformed one', () => {
    expect(mapWorkspace({ id: 'x', commercial_access: pausedAccess() }).commercialAccess?.state).toBe('paused');
    expect(mapWorkspace({ id: 'x', commercial_access: { state: 'paused' } }).commercialAccess).toBeNull();
    expect(mapWorkspace({ id: 'x' }).commercialAccess).toBeNull();
  });
});

// ---- PAYG channel and discount policy ------------------------------------------------------------------------------

describe('commission channels and discount basis', () => {
  const channelTerms = (): CommissionTerms => terms({
    billable_sources: ['whatsapp_ai', 'table_qr'],
    billable_channels: [{ key: 'whatsapp_ai', label: 'WhatsApp' }, { key: 'table_qr', label: 'Dine-in (table QR)' }],
    free_channels: [{ key: 'web', label: 'Web menu' }],
    channels_sentence: 'Commission applies to: WhatsApp, Dine-in (table QR). Not charged: Web menu.',
    discount_basis: 'before_discount',
    discount_basis_sentence: 'Commission is calculated on the full menu price, before deals and discounts.',
  });
  const channels = [
    { key: 'whatsapp_ai', label: 'WhatsApp', charged: true, open: true },
    { key: 'web', label: 'Web menu', charged: false, open: true },
    { key: 'table_qr', label: 'Dine-in (table QR)', charged: true, open: false, reason: 'PREPAID_TOP_UP_REQUIRED' },
  ];

  it('shows the server sentences and a plain status per channel, never a raw code', async () => {
    openRestaurant('a', 'owner', access());
    summaryApi.get.mockResolvedValue(summary({ commission: { ...summary().commission!, current: channelTerms(), channels } }));
    wrap(<WalletBillingSettings />);

    const card = await screen.findByTestId('commission-card');
    // The per-channel list says which channels are charged, so the server's sentence is not repeated next to it.
    expect(screen.queryByTestId('commission-channels-sentence')).toBeNull();
    // The discount basis is stated once, and it is the restaurant's own (before discounts here), never a fixed "after any discount".
    expect(screen.getByTestId('commission-basis').textContent).toContain('before any discount');
    expect(screen.getByTestId('commission-basis').textContent).not.toContain('after any discount');
    expect(screen.getByTestId('commission-channel-whatsapp_ai').textContent).toBe('WhatsApp: charged');
    expect(screen.getByTestId('commission-channel-web').textContent).toBe('Web menu: free');
    expect(screen.getByTestId('commission-channel-table_qr').textContent).toBe('Dine-in (table QR): charged, paused: add funds to take orders again');
    expect(card.textContent).not.toMatch(/PREPAID_TOP_UP_REQUIRED|table_qr|whatsapp_ai/);
    expect(card.textContent).not.toContain('WhatsApp AI orders only');

    fireEvent.click(within(card).getByTestId('commission-channels-add-funds'));
    expect(await screen.findByTestId('add-money-step-1')).toBeTruthy();
  });

  it('keeps the WhatsApp-only wording when the server sends no channel fields', async () => {
    openRestaurant('a', 'owner', access());
    summaryApi.get.mockResolvedValue(summary());
    wrap(<WalletBillingSettings />);
    expect((await screen.findByTestId('commission-who')).textContent).toContain('WhatsApp AI orders only');
    expect(screen.queryByTestId('commission-channel-list')).toBeNull();
  });

  it('says so when nothing is charged and offers no top-up when every channel is open', async () => {
    openRestaurant('a', 'owner', access());
    const none = { ...channelTerms(), billable_sources: [], billable_channels: [], free_channels: channels.map(({ key, label }) => ({ key, label })), channels_sentence: 'No commission is charged on any channel.' };
    summaryApi.get.mockResolvedValue(summary({ commission: { ...summary().commission!, current: none, channels: channels.map((c) => ({ ...c, charged: false, open: true, reason: undefined })) } }));
    wrap(<WalletBillingSettings />);
    expect((await screen.findByTestId('commission-channels-sentence')).textContent).toBe('No commission is charged on any channel.');
    expect(screen.getByTestId('commission-channel-whatsapp_ai').textContent).toBe('WhatsApp: free');
    expect(screen.queryByTestId('commission-channels-add-funds')).toBeNull();
  });

  it('the how-charges sentence no longer claims WhatsApp only when channels are known', () => {
    // channelTerms() charges before discounts, so the sentence must say so (it used to say "after any discount" regardless).
    expect(commissionSentence(channelTerms(), (m: number) => `Rs. ${m / 100}`)).toBe('You pay 5% on the value of the menu items before any discount (delivery is not charged), on completed orders. AI costs are included.');
    expect(commissionSentence({ ...channelTerms(), discount_basis: 'after_discount' }, (m: number) => `Rs. ${m / 100}`)).toBe('You pay 5% on the value of the menu items after any discount (delivery is not charged), on completed orders. AI costs are included.');
  });
});
