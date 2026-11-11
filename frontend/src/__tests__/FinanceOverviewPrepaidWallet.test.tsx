// @vitest-environment jsdom
import { act } from 'react';
import { createRoot, type Root } from 'react-dom/client';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { MemoryRouter, Route, Routes } from 'react-router-dom';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { FinanceOverview } from '../features/superadmin/finance/FinanceOverview';
import { commercialBillingAdminApi } from '../features/superadmin/api/commercialBillingAdminApi';

vi.mock('../features/superadmin/api/commercialBillingAdminApi', async (importOriginal) => {
  const actual = await importOriginal<typeof import('../features/superadmin/api/commercialBillingAdminApi')>();
  return { ...actual, commercialBillingAdminApi: { overview: vi.fn(), payments: vi.fn() } };
});

const mockedApi = vi.mocked(commercialBillingAdminApi);
const money = (minor: number, formatted: string) => ({ minor, formatted, currency: 'PKR' });
const text = () => document.body.textContent ?? '';
const byId = (id: string) => document.querySelector(`[data-testid="${id}"]`)?.textContent ?? '';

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

describe('Finance Overview prepaid wallet section', () => {
  let container: HTMLDivElement;
  let root: Root;

  beforeEach(() => {
    vi.clearAllMocks();
    container = document.createElement('div');
    document.body.appendChild(container);
    root = createRoot(container);
    mockedApi.payments.mockResolvedValue({ data: [], meta: { current_page: 1, last_page: 1, per_page: 1, total: 0 } });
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
          <MemoryRouter initialEntries={['/admin/finance?section=overview']}>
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

  it('keeps prepaid and weekly figures distinct and never labels top-ups as revenue', async () => {
    mockedApi.overview.mockResolvedValue({
      ...baseOverview,
      prepaid_wallet: {
        net_topups_received: money(1200000, 'Rs. 12000.00'),
        net_commissions_collected: money(85000, 'Rs. 850.00'),
        current_balance: money(900000, 'Rs. 9000.00'),
        current_reserved: money(40000, 'Rs. 400.00'),
        current_available: money(860000, 'Rs. 8600.00'),
        wallet_count: 7,
      },
    });
    await render();

    // Legacy weekly figures still render with their own values.
    expect(byId('kpi-accrued-fees')).toContain('Rs. 450.00');
    expect(byId('kpi-collected')).toContain('Rs. 300.00');
    expect(byId('kpi-amount-due')).toContain('Rs. 800.00');
    expect(byId('kpi-overdue')).toContain('Rs. 200.00');
    expect(text()).toContain('Weekly Bills Collected');

    // Prepaid figures are shown separately.
    expect(byId('kpi-wallet-topups')).toContain('Rs. 12000.00');
    expect(byId('kpi-wallet-commissions')).toContain('Rs. 850.00');
    expect(byId('kpi-wallet-balance')).toContain('Rs. 9000.00');
    expect(byId('kpi-wallet-reserved')).toContain('Rs. 400.00');
    expect(byId('kpi-wallet-available')).toContain('Rs. 8600.00');

    // Top-ups are described as restaurant funds, not revenue; the weekly collected value is not the wallet value.
    const section = document.querySelector('[data-testid="prepaid-wallet-section"]')?.textContent ?? '';
    expect(section).toContain('not OrderPilot revenue');
    expect(section).toContain('not added to the weekly totals');
    expect(section).not.toMatch(/Revenue\s*\(/i);
    expect(byId('kpi-wallet-topups')).not.toContain('Rs. 300.00');

    // Accrued OrderPilot Fees already include prepaid commissions, so the two must never be read as additive revenue.
    expect(byId('kpi-accrued-fees-scope')).toContain('weekly and prepaid restaurants');
    expect(byId('kpi-accrued-fees-scope')).toContain('Includes the prepaid wallet commissions below');
    expect(byId('kpi-wallet-commissions-scope')).toContain('included in OrderPilot Fees, not extra revenue');
    expect(section).toContain('never add them to it');
  });

  it('labels wallet balances as current and unaffected by the date selector', async () => {
    mockedApi.overview.mockResolvedValue({
      ...baseOverview,
      prepaid_wallet: {
        net_topups_received: money(0, 'Rs. 0.00'),
        net_commissions_collected: money(0, 'Rs. 0.00'),
        current_balance: money(500, 'Rs. 5.00'),
        current_reserved: money(0, 'Rs. 0.00'),
        current_available: money(500, 'Rs. 5.00'),
        wallet_count: 1,
      },
    });
    await render();

    const balances = document.querySelector('[data-testid="wallet-current-balances"]')?.textContent ?? '';
    expect(balances).toContain('Current wallet balances');
    expect(balances).toContain('not affected by the date selector');
    expect(text()).toContain('Selected period');
  });

  it('shows negative net receipts after a later reversal without clamping', async () => {
    mockedApi.overview.mockResolvedValue({
      ...baseOverview,
      prepaid_wallet: {
        net_topups_received: money(-100000, '-Rs. 1000.00'),
        net_commissions_collected: money(-3000, '-Rs. 30.00'),
        current_balance: money(0, 'Rs. 0.00'),
        current_reserved: money(0, 'Rs. 0.00'),
        current_available: money(0, 'Rs. 0.00'),
        wallet_count: 1,
      },
    });
    await render();

    expect(byId('kpi-wallet-topups')).toContain('-Rs. 1000.00');
    expect(byId('kpi-wallet-commissions')).toContain('-Rs. 30.00');
  });

  it('renders zeros when there is no wallet activity, and when the API omits prepaid_wallet', async () => {
    mockedApi.overview.mockResolvedValue({ ...baseOverview });
    await render();

    expect(byId('kpi-wallet-topups')).toContain('Rs. 0.00');
    expect(byId('kpi-wallet-commissions')).toContain('Rs. 0.00');
    expect(byId('kpi-wallet-balance')).toContain('Rs. 0.00');
    expect(byId('kpi-collected')).toContain('Rs. 300.00');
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
    expect(text()).toContain('Failed to load finance overview');
    expect(document.querySelector('[data-testid="prepaid-wallet-section"]')).toBeNull();
  });
});
