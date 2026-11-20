// @vitest-environment jsdom
import { act } from 'react';
import { createRoot, type Root } from 'react-dom/client';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { MemoryRouter, Route, Routes } from 'react-router-dom';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { FinanceOverview } from '../features/superadmin/finance/FinanceOverview';
import { commercialBillingAdminApi } from '../features/superadmin/api/commercialBillingAdminApi';
import { prepaidAdminApi, type PaygOverview } from '../features/superadmin/api/prepaidAdminApi';

vi.mock('../features/superadmin/api/commercialBillingAdminApi', async (importOriginal) => {
  const actual = await importOriginal<typeof import('../features/superadmin/api/commercialBillingAdminApi')>();
  return { ...actual, commercialBillingAdminApi: { overview: vi.fn(), payments: vi.fn() } };
});
vi.mock('../features/superadmin/api/prepaidAdminApi', async (importOriginal) => {
  const actual = await importOriginal<typeof import('../features/superadmin/api/prepaidAdminApi')>();
  return { ...actual, prepaidAdminApi: { overview: vi.fn() } };
});

const mockedApi = vi.mocked(commercialBillingAdminApi);
const mockedPayg = vi.mocked(prepaidAdminApi);
const money = (minor: number, formatted: string) => ({ minor, formatted, currency: 'PKR' });
const text = () => document.body.textContent ?? '';
const byId = (id: string) => document.querySelector(`[data-testid="${id}"]`)?.textContent ?? '';

const payg = (over: Partial<PaygOverview> = {}): PaygOverview => ({
  generated_at: '2026-11-20T10:00:00Z',
  lifecycle: { mode: 'off', tracking: false, enforcing: false, grace_configured: false },
  cohorts: { payg_total: 1, legacy_weekly: 74, trial_active: 1, trial_ended: 0, no_trial_dates: 0, no_available_after_trial: 0, suspended: 0 },
  wallet_health: { negative_count: 0, negative_total_minor: 0 },
  access_states_recorded: { healthy: 0, grace: 0, paused: 0, not_tracked: 1 },
  incidents: { open: 0, acknowledged: 0, cleared_unresolved: 0, resolved: 0, outstanding: 0 },
  topups_pending: { count: 0, total_minor: 0, oldest_submitted_at: null },
  platform_pricing: { available: true, version: 1, commission_basis_points: 500, source: 'payg_global' },
  anomalies: { no_stored_pricing: 0, pricing_unavailable: 0, ledger_mismatch: 0, ledger_mismatch_deleted: 0, negative_balance: 0, suspended_but_funded: 0, expired_addons: 0 },
  ...over,
});

const baseOverview = {
  period: { start: '2026-10-01T00:00:00Z', end: '2026-11-01T00:00:00Z', semantics: '[start,end)' },
  active_billed_businesses: 4,
  billable_orders: 45,
  eligible_order_value: money(450000, 'Rs. 4500.00'),
  accrued_gross_fee: money(45000, 'Rs. 450.00'),
  gross_revenue: money(45000, 'Rs. 450.00'),
  net_revenue: money(45000, 'Rs. 450.00'),
  collected: money(30000, 'Rs. 300.00'),
  outstanding: money(15000, 'Rs. 150.00'),
  adjustments: money(0, 'Rs. 0.00'),
  finalized_payable: money(45000, 'Rs. 450.00'),
  currency: 'PKR',
  receivables: {
    amount_due: money(80000, 'Rs. 800.00'),
    overdue: money(20000, 'Rs. 200.00'),
    outstanding_statement_count: 3,
    overdue_statement_count: 1,
  },
};

const wallet = (over: Record<string, unknown> = {}) => ({
  net_topups_received: money(1200000, 'Rs. 12000.00'),
  net_commissions_collected: money(85000, 'Rs. 850.00'),
  current_balance: money(900000, 'Rs. 9000.00'),
  current_reserved: money(40000, 'Rs. 400.00'),
  current_available: money(860000, 'Rs. 8600.00'),
  wallet_count: 7,
  ...over,
});

describe('Finance Overview', () => {
  let container: HTMLDivElement;
  let root: Root;

  beforeEach(() => {
    vi.clearAllMocks();
    container = document.createElement('div');
    document.body.appendChild(container);
    root = createRoot(container);
    mockedApi.payments.mockResolvedValue({ data: [], meta: { current_page: 1, last_page: 1, per_page: 1, total: 0 } });
    mockedPayg.overview.mockResolvedValue(payg());
  });

  afterEach(() => {
    act(() => root.unmount());
    container.remove();
  });

  const render = async () => {
    const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false, gcTime: 0 } } });
    await act(async () => {
      root.render(
        <QueryClientProvider client={queryClient}>
          <MemoryRouter initialEntries={['/admin/finance']}>
            <Routes>
              <Route path="/admin/finance" element={<FinanceOverview />} />
            </Routes>
          </MemoryRouter>
        </QueryClientProvider>,
      );
    });
    for (let i = 0; i < 5; i++) {
      await act(async () => {
        await new Promise((r) => setTimeout(r, 20));
      });
    }
  };

  it('keeps fees earned, wallet funds and legacy receivables distinct, and never labels top-ups as revenue', async () => {
    mockedApi.overview.mockResolvedValue({ ...baseOverview, prepaid_wallet: wallet() });
    await render();

    expect(byId('kpi-accrued-fees')).toContain('Rs. 450.00');
    expect(byId('kpi-accrued-fees-scope')).toContain('Earned, not cash received');
    expect(byId('kpi-accrued-fees-scope')).toContain('Includes the wallet commissions below');

    // Wallet funds are held for restaurants, with held funds separate from available ones.
    expect(byId('kpi-wallet-balance')).toContain('Rs. 9000.00');
    expect(text()).toContain('not revenue');
    const section = byId('prepaid-wallet-section');
    expect(section).toContain('top-ups are never revenue');
    expect(section).toContain('never add them to it');
    expect(byId('kpi-wallet-topups')).toContain('Rs. 12000.00');
    expect(byId('kpi-wallet-commissions')).toContain('Rs. 850.00');
    expect(byId('kpi-wallet-commissions-scope')).toContain('Already included in Fees earned, not extra revenue');
    expect(byId('kpi-wallet-reserved')).toContain('Rs. 400.00');
    expect(byId('kpi-wallet-available')).toContain('Rs. 8600.00');

    // Legacy weekly figures keep their own values, in their own section.
    expect(byId('kpi-collected')).toContain('Rs. 300.00');
    expect(byId('kpi-amount-due')).toContain('Rs. 800.00');
    expect(byId('kpi-overdue')).toContain('Rs. 200.00');
    expect(byId('legacy-receivables')).toContain('excludes wallets');
  });

  it('says what every figure covers (this period, right now, all time)', async () => {
    mockedApi.overview.mockResolvedValue({ ...baseOverview, prepaid_wallet: wallet() });
    await render();
    const balances = byId('wallet-current-balances');
    expect(balances).toContain('Right now');
    expect(balances).toContain('not affected by the period');
    expect(text()).toContain('This period');
    expect(byId('legacy-receivables')).toContain('All time');
  });

  it('shows negative net receipts after a later reversal without clamping', async () => {
    mockedApi.overview.mockResolvedValue({
      ...baseOverview,
      prepaid_wallet: wallet({ net_topups_received: money(-100000, '-Rs. 1000.00'), net_commissions_collected: money(-3000, '-Rs. 30.00'), current_balance: money(0, 'Rs. 0.00') }),
    });
    await render();
    expect(byId('kpi-wallet-topups')).toContain('-Rs. 1000.00');
    expect(byId('kpi-wallet-commissions')).toContain('-Rs. 30.00');
  });

  it('does not invent a wallet position or a 100% rate when the server sent none', async () => {
    mockedApi.overview.mockResolvedValue({ ...baseOverview });
    await render();
    expect(byId('kpi-wallet-balance')).toBe('—');
    expect(text()).not.toContain('100%');
    expect(byId('kpi-collected')).toContain('Rs. 300.00');
  });

  it('lists only real exceptions in the attention queue, each with its destination', async () => {
    mockedApi.overview.mockResolvedValue({ ...baseOverview, prepaid_wallet: wallet() });
    mockedPayg.overview.mockResolvedValue(payg({
      topups_pending: { count: 2, total_minor: 450000, oldest_submitted_at: null },
      wallet_health: { negative_count: 1, negative_total_minor: 5000 },
      incidents: { open: 1, acknowledged: 0, cleared_unresolved: 0, resolved: 0, outstanding: 1 },
    }));
    mockedApi.payments.mockResolvedValue({ data: [], meta: { current_page: 1, last_page: 1, per_page: 1, total: 3 } });
    await render();

    const queue = byId('attention-queue');
    expect(queue).toContain('2 wallet top-ups waiting for verification');
    expect(queue).toContain('1 wallet is below zero');
    expect(queue).toContain('1 unresolved finance incident');
    expect(queue).toContain('1 overdue weekly bill');
    expect(queue).toContain('3 weekly payment claims waiting for verification');
    // Zero-count anomalies are not listed at all.
    expect(queue).not.toContain('ledger');
    expect(queue).not.toContain('no resolvable price');
    expect(byId('kpi-attention')).toBe('5');
    const negative = document.querySelector('[data-testid="attention-negative"] a') as HTMLAnchorElement;
    expect(negative.getAttribute('href')).toBe('/admin/finance?section=restaurants&model=payg&pcohort=negative');
    const topups = document.querySelector('[data-testid="attention-topups"] a') as HTMLAnchorElement;
    expect(topups.getAttribute('href')).toBe('/admin/finance?section=wallets');
  });

  it('shows one calm line when nothing needs attention, and flags an incomplete list when exceptions cannot be loaded', async () => {
    mockedApi.overview.mockResolvedValue({ ...baseOverview, receivables: { ...baseOverview.receivables, overdue_statement_count: 0 }, prepaid_wallet: wallet() });
    await render();
    expect(byId('attention-empty')).toContain('Nothing needs attention');
    expect(byId('kpi-attention')).toBe('0');

    act(() => root.unmount());
    root = createRoot(container);
    mockedPayg.overview.mockRejectedValue(new Error('down'));
    await render();
    expect(byId('attention-queue')).toContain('could not be loaded');
    expect(document.querySelector('[data-testid="attention-empty"]')).toBeNull();
  });

  it('keeps the loading and error states', async () => {
    mockedApi.overview.mockReturnValue(new Promise(() => {}) as never);
    await render();
    expect(document.querySelector('[data-testid="prepaid-wallet-section"]')).toBeNull();
    expect(document.querySelectorAll('[class*="animate-pulse"]').length).toBeGreaterThan(0);

    act(() => root.unmount());
    root = createRoot(container);
    mockedApi.overview.mockRejectedValue(new Error('boom'));
    await render();
    expect(text()).toContain('could not be loaded');
    expect(document.querySelector('[data-testid="prepaid-wallet-section"]')).toBeNull();
  });
});
