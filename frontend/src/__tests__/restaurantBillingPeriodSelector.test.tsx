// @vitest-environment jsdom
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { act, cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';
import { MemoryRouter, useLocation, useNavigate } from 'react-router-dom';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';

import { RestaurantFinanceProfile } from '../features/superadmin/finance/profile/RestaurantFinanceProfile';
import { commercialBillingAdminApi } from '../features/superadmin/api/commercialBillingAdminApi';

// The pay-as-you-go read-model sections are covered by phase9SuperAdminPayg; here only the period and the wallet totals matter.
vi.mock('../features/superadmin/finance/payg/PrepaidRestaurantPanel', () => {
  const stub = (id: string) => () => <div data-testid={`stub-${id}`} />;
  return {
    WalletPositionSection: stub('position'), CommissionTermsCard: stub('terms'), AccessSection: stub('access'), FeaturesSection: stub('features'),
    WhatsAppSection: stub('whatsapp'), ContributionSection: stub('contribution'), HistorySection: stub('history'),
  };
});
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
      <MemoryRouter initialEntries={[entry]}><Probe /><RestaurantFinanceProfile businessId="biz-1" /></MemoryRouter>
    </QueryClientProvider>,
  );
}

const lastWalletPeriod = () => api.restaurantWalletSummary.mock.calls.at(-1)?.[1];
const walletTopUps = () => screen.getByTestId('wallet-period-topups').textContent;

beforeEach(() => {
  vi.clearAllMocks();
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

const RESTAURANT_WALLET = '/admin/finance/restaurants/biz-1';

describe('Restaurant profile activity period', () => {
  it('Previous Month changes the wallet totals of the open restaurant', async () => {
    wrap(RESTAURANT_WALLET);
    await waitFor(() => expect(walletTopUps()).toBe('Rs. 1000.00'));
    expect(lastWalletPeriod()).toEqual(CURRENT);

    fireEvent.click(screen.getByText('Previous Month'));

    await waitFor(() => expect(walletTopUps()).toBe('Rs. 2000.00'));
    expect(lastWalletPeriod()).toEqual(PREVIOUS);
    expect(screen.getByTestId('restaurant-billing-period-label').textContent).toContain('Previous Month');

    expect(params().get('period')).toBe('previous');
    expect(location.pathname).toBe('/admin/finance/restaurants/biz-1');
    expect(screen.getByTestId('restaurant-wallet-tab')).toBeTruthy();
  });

  it('a custom range applies its inclusive end date as the exclusive UTC end to the wallet totals', async () => {
    wrap(RESTAURANT_WALLET);
    await waitFor(() => expect(walletTopUps()).toBe('Rs. 1000.00'));

    fireEvent.click(screen.getByText('Custom Range'));
    expect(screen.getByTestId('restaurant-billing-custom-range')).toBeTruthy();
    fireEvent.change(screen.getByLabelText('Period start date'), { target: { value: '2026-08-05' } });
    fireEvent.change(screen.getByLabelText('Period end date'), { target: { value: '2026-08-20' } });
    fireEvent.click(screen.getByText('Apply Range'));

    await waitFor(() => expect(walletTopUps()).toBe('Rs. 3000.00'));
    expect(lastWalletPeriod()).toEqual(CUSTOM);
    expect(screen.getByTestId('restaurant-billing-period-label').textContent).toBe('2026-08-05 to 2026-08-20');
    expect(screen.getByTestId('wallet-period-label').textContent).toBe('2026-08-05 to 2026-08-20');
    expect([params().get('period'), params().get('start'), params().get('end')]).toEqual(['custom', '2026-08-05', '2026-08-20']);
    expect(location.pathname).toBe('/admin/finance/restaurants/biz-1');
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

    act(() => navigateTo(-1)); // the original current month
    await waitFor(() => expect(walletTopUps()).toBe('Rs. 1000.00'));
    expect(params().get('period')).toBeNull();

    act(() => navigateTo(3)); // forward to the applied custom range
    await waitFor(() => expect(walletTopUps()).toBe('Rs. 3000.00'));
    expect((screen.getByLabelText('Period start date') as HTMLInputElement).value).toBe('2026-08-05');
    expect((screen.getByLabelText('Period end date') as HTMLInputElement).value).toBe('2026-08-20');
    expect(location.pathname).toBe('/admin/finance/restaurants/biz-1');
  });

  it('Reset returns a custom range to the current month', async () => {
    wrap('/admin/finance/restaurants/biz-1?period=custom&start=2026-08-05&end=2026-08-20');
    await waitFor(() => expect(lastWalletPeriod()).toEqual(CUSTOM));
    fireEvent.click(screen.getByText('Reset'));
    await waitFor(() => expect(lastWalletPeriod()).toEqual(CURRENT));
    expect([params().get('period'), params().get('start'), params().get('end')]).toEqual(['current', null, null]);
  });
});
