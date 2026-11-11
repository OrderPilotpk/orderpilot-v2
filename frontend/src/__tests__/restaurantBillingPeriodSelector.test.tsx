// @vitest-environment jsdom
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { act, cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';
import { MemoryRouter, useLocation, useNavigate } from 'react-router-dom';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';

import { FinanceRestaurantBilling } from '../features/superadmin/finance/FinanceRestaurantBilling';
import { commercialBillingAdminApi } from '../features/superadmin/api/commercialBillingAdminApi';

vi.mock('sonner', () => ({ toast: { info: vi.fn(), success: vi.fn(), error: vi.fn() } }));
vi.mock('../features/superadmin/api/commercialBillingAdminApi', async (importOriginal) => {
  const actual = await importOriginal<typeof import('../features/superadmin/api/commercialBillingAdminApi')>();
  return {
    ...actual,
    commercialBillingAdminApi: {
      businesses: vi.fn(), allStatements: vi.fn(), statement: vi.fn(),
      business: vi.fn(), accountLimit: vi.fn(), restaurantWallet: vi.fn(), restaurantWalletTransactions: vi.fn(),
      restaurantWalletSummary: vi.fn(), walletTopUps: vi.fn(), statements: vi.fn(), payments: vi.fn(), orders: vi.fn(),
    },
  };
});

const api = vi.mocked(commercialBillingAdminApi);
const meta = (total = 0) => ({ current_page: 1, last_page: 1, per_page: 15, total });
const rs = (minor: number) => ({ minor, formatted: `Rs. ${(minor / 100).toFixed(2)}`, currency: 'PKR' });

const now = new Date();
const monthStart = (offset: number) => new Date(Date.UTC(now.getUTCFullYear(), now.getUTCMonth() + offset, 1)).toISOString();
const CURRENT = { period_start: monthStart(0), period_end: monthStart(1) };
const PREVIOUS = { period_start: monthStart(-1), period_end: monthStart(0) };
const CUSTOM = { period_start: '2026-08-05T00:00:00.000Z', period_end: '2026-08-21T00:00:00.000Z' }; // 5–20 Aug inclusive

// Server figures per period start: list fees and the restaurant's wallet totals differ by period.
const feeFor: Record<string, number> = { [CURRENT.period_start]: 111_00, [PREVIOUS.period_start]: 222_00, [CUSTOM.period_start]: 333_00 };
const topUpsFor: Record<string, number> = { [CURRENT.period_start]: 1_000_00, [PREVIOUS.period_start]: 2_000_00, [CUSTOM.period_start]: 3_000_00 };

const row = (fee: number) => ({
  id: 'biz-1', name: 'Karachi Biryani', slug: 'karachi-biryani', billing_status: 'active' as const,
  current_rate: { version: 1, basis_points: 300, percent: '3%' }, billable_orders: 2, eligible_order_value: rs(fee * 10),
  accrued_gross_fee: rs(fee), estimated_open_charges: rs(0), finalized_payable: rs(0), collected: rs(0), outstanding: rs(0),
  receivables: { amount_due: rs(0), overdue: rs(0), outstanding_statement_count: 0, overdue_statement_count: 0 },
});

let location: ReturnType<typeof useLocation>;
let navigateTo: ReturnType<typeof useNavigate>;
function Probe() {
  location = useLocation();
  navigateTo = useNavigate();
  return null;
}
const params = () => new URLSearchParams(location.search);

function wrap(entry: string) {
  return render(
    <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
      <MemoryRouter initialEntries={[entry]}><Probe /><FinanceRestaurantBilling /></MemoryRouter>
    </QueryClientProvider>,
  );
}

const lastListPeriod = () => {
  const filters = api.businesses.mock.calls.at(-1)?.[0] ?? {};
  return { period_start: filters.period_start, period_end: filters.period_end };
};
const lastWalletPeriod = () => api.restaurantWalletSummary.mock.calls.at(-1)?.[1];
const walletTopUps = () => screen.getByTestId('wallet-period-topups').textContent;

beforeEach(() => {
  vi.clearAllMocks();
  api.businesses.mockImplementation((async (filters: { period_start?: string }) => ({ data: [row(feeFor[filters.period_start ?? ''] ?? 0)], meta: meta(1) })) as never);
  api.business.mockResolvedValue({
    business: { id: 'biz-1', name: 'Karachi Biryani', slug: 'karachi-biryani', currency: 'PKR' }, billing_status: 'active',
    overview: { period: { start: CURRENT.period_start, end: CURRENT.period_end, label: 'This month' }, orders_handled: 0 },
    current_pricing_version: null, pricing_versions: [],
  } as never);
  api.accountLimit.mockResolvedValue({
    configured: false, account_limit: null, state: 'not_configured',
    restriction: { state: 'unrestricted', is_restricted: false, new_billable_orders_allowed: true, restricted_at: null, reason: null, restricted_by_id: null },
    exposure: { amount_minor: 0, currency: 'PKR' },
    breakdown: { finalized_outstanding_minor: 0, unbilled_fee_minor: 0, unbilled_adjustments_minor: 0, unbilled_accrued_minor: 0 },
    remaining_headroom_minor: null, over_limit_minor: null, other_currency_exposure: [],
  } as never);
  api.restaurantWallet.mockResolvedValue({ billing_mode: 'prepaid_payg', is_prepaid: true, wallet: { currency: 'PKR', balance_minor: 5_000_00, reserved_minor: 0, available_minor: 5_000_00 } });
  api.restaurantWalletTransactions.mockResolvedValue({ data: [], meta: meta() } as never);
  api.walletTopUps.mockResolvedValue({ data: [], meta: meta() } as never);
  api.restaurantWalletSummary.mockImplementation(async (businessId, period) => ({
    business_id: businessId, period: { start: period.period_start, end: period.period_end, semantics: '[start,end)' }, currency: 'PKR',
    net_topups_received: rs(topUpsFor[period.period_start] ?? 0), net_commissions_collected: rs(0),
  }));
});
afterEach(cleanup);

const RESTAURANT_WALLET = '/admin/finance?section=restaurants&business_id=biz-1&detail_tab=wallet';

describe('Restaurant Billing period selector', () => {
  it('Previous Month changes the list metrics and the open restaurant\'s wallet totals, keeping the restaurant open', async () => {
    wrap(RESTAURANT_WALLET);
    await waitFor(() => expect(walletTopUps()).toBe('Rs. 1000.00'));
    expect(lastListPeriod()).toEqual(CURRENT);
    expect(screen.getAllByText('Rs. 111.00').length).toBeGreaterThan(0);

    fireEvent.click(screen.getByText('Previous Month'));

    await waitFor(() => expect(walletTopUps()).toBe('Rs. 2000.00'));
    expect(lastWalletPeriod()).toEqual(PREVIOUS);
    await waitFor(() => expect(lastListPeriod()).toEqual(PREVIOUS));
    await waitFor(() => expect(screen.getAllByText('Rs. 222.00').length).toBeGreaterThan(0));
    expect(screen.getByTestId('restaurant-billing-period-label').textContent).toContain('Previous Month');

    expect(params().get('period')).toBe('previous');
    expect(params().get('business_id')).toBe('biz-1');
    expect(params().get('detail_tab')).toBe('wallet');
    expect(params().get('section')).toBe('restaurants');
    expect(screen.getByTestId('restaurant-wallet-tab')).toBeTruthy();
  });

  it('a custom range applies its inclusive end date as the exclusive UTC end, to the list and the wallet totals', async () => {
    wrap(RESTAURANT_WALLET);
    await waitFor(() => expect(walletTopUps()).toBe('Rs. 1000.00'));

    fireEvent.click(screen.getByText('Custom Range'));
    expect(screen.getByTestId('restaurant-billing-custom-range')).toBeTruthy();
    fireEvent.change(screen.getByLabelText('Period start date'), { target: { value: '2026-08-05' } });
    fireEvent.change(screen.getByLabelText('Period end date'), { target: { value: '2026-08-20' } });
    fireEvent.click(screen.getByText('Apply Range'));

    await waitFor(() => expect(walletTopUps()).toBe('Rs. 3000.00'));
    expect(lastWalletPeriod()).toEqual(CUSTOM);
    await waitFor(() => expect(lastListPeriod()).toEqual(CUSTOM));
    expect(screen.getByTestId('restaurant-billing-period-label').textContent).toBe('2026-08-05 to 2026-08-20');
    expect(screen.getByTestId('wallet-period-label').textContent).toBe('2026-08-05 to 2026-08-20');
    expect([params().get('period'), params().get('start'), params().get('end')]).toEqual(['custom', '2026-08-05', '2026-08-20']);
    expect([params().get('business_id'), params().get('detail_tab')]).toEqual(['biz-1', 'wallet']);
  });

  it('rejects an incomplete or reversed custom range without changing the period', async () => {
    wrap(RESTAURANT_WALLET);
    await waitFor(() => expect(walletTopUps()).toBe('Rs. 1000.00'));
    fireEvent.click(screen.getByText('Custom Range'));
    const before = api.restaurantWalletSummary.mock.calls.length;

    fireEvent.click(screen.getByText('Apply Range'));
    expect(screen.getByRole('alert', { hidden: true }).textContent).toBe('Both start and end dates are required.');
    fireEvent.change(screen.getByLabelText('Period start date'), { target: { value: '2026-08-20' } });
    fireEvent.change(screen.getByLabelText('Period end date'), { target: { value: '2026-08-05' } });
    fireEvent.click(screen.getByText('Apply Range'));
    expect(screen.getByRole('alert', { hidden: true }).textContent).toBe('End date must be after start date.');

    expect(params().get('start')).toBeNull();
    expect(api.restaurantWalletSummary.mock.calls.slice(before).every(([, p]) => p.period_start === CURRENT.period_start)).toBe(true);
  });

  it('browser back and forward restore each period, its totals and the custom inputs', async () => {
    wrap(RESTAURANT_WALLET);
    await waitFor(() => expect(walletTopUps()).toBe('Rs. 1000.00'));
    fireEvent.click(screen.getByText('Previous Month'));
    await waitFor(() => expect(walletTopUps()).toBe('Rs. 2000.00'));
    fireEvent.click(screen.getByText('Custom Range'));
    fireEvent.change(screen.getByLabelText('Period start date'), { target: { value: '2026-08-05' } });
    fireEvent.change(screen.getByLabelText('Period end date'), { target: { value: '2026-08-20' } });
    fireEvent.click(screen.getByText('Apply Range'));
    await waitFor(() => expect(walletTopUps()).toBe('Rs. 3000.00'));

    act(() => navigateTo(-1)); // "Custom Range" without dates
    act(() => navigateTo(-1)); // Previous Month
    await waitFor(() => expect(walletTopUps()).toBe('Rs. 2000.00'));
    expect(params().get('period')).toBe('previous');
    await waitFor(() => expect(lastListPeriod()).toEqual(PREVIOUS));

    act(() => navigateTo(-1)); // the original current month
    await waitFor(() => expect(walletTopUps()).toBe('Rs. 1000.00'));
    expect(params().get('period')).toBeNull();

    act(() => navigateTo(3)); // forward to the applied custom range
    await waitFor(() => expect(walletTopUps()).toBe('Rs. 3000.00'));
    expect((screen.getByLabelText('Period start date') as HTMLInputElement).value).toBe('2026-08-05');
    expect((screen.getByLabelText('Period end date') as HTMLInputElement).value).toBe('2026-08-20');
    expect([params().get('business_id'), params().get('detail_tab')]).toEqual(['biz-1', 'wallet']);
  });

  it('Reset returns a custom range to the current month', async () => {
    wrap('/admin/finance?section=restaurants&period=custom&start=2026-08-05&end=2026-08-20');
    await waitFor(() => expect(lastListPeriod()).toEqual(CUSTOM));
    fireEvent.click(screen.getByText('Reset'));
    await waitFor(() => expect(lastListPeriod()).toEqual(CURRENT));
    expect([params().get('period'), params().get('start'), params().get('end')]).toEqual(['current', null, null]);
    expect(params().get('section')).toBe('restaurants');
  });
});
