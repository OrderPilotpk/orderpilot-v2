// @vitest-environment jsdom
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { cleanup, render, screen, waitFor } from '@testing-library/react';
import { MemoryRouter } from 'react-router-dom';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';

import { RestaurantWalletTab } from '../features/superadmin/finance/RestaurantWalletTab';
import { commercialBillingAdminApi } from '../features/superadmin/api/commercialBillingAdminApi';

vi.mock('../features/superadmin/api/commercialBillingAdminApi', async (importOriginal) => {
  const actual = await importOriginal<typeof import('../features/superadmin/api/commercialBillingAdminApi')>();
  return {
    ...actual,
    commercialBillingAdminApi: {
      restaurantWallet: vi.fn(), restaurantWalletTransactions: vi.fn(), walletTopUps: vi.fn(), restaurantWalletSummary: vi.fn(),
    },
  };
});

const api = vi.mocked(commercialBillingAdminApi);
const meta = { current_page: 1, last_page: 1, per_page: 20, total: 0 };
const rs = (minor: number) => ({ minor, formatted: `Rs. ${(minor / 100).toFixed(2)}`, currency: 'PKR' });
const OCT = { period_start: '2026-10-01T00:00:00.000Z', period_end: '2026-11-01T00:00:00.000Z', label: 'October' };
const NOV = { period_start: '2026-11-01T00:00:00.000Z', period_end: '2026-12-01T00:00:00.000Z', label: 'November' };

// Each restaurant and period has its own server totals.
const totals: Record<string, number> = {
  'biz-1|2026-10-01T00:00:00.000Z': 111_00,
  'biz-1|2026-11-01T00:00:00.000Z': 222_00,
  'biz-2|2026-10-01T00:00:00.000Z': 999_00,
};

beforeEach(() => {
  vi.clearAllMocks();
  api.restaurantWallet.mockResolvedValue({ billing_mode: 'prepaid_payg', is_prepaid: true, wallet: { currency: 'PKR', balance_minor: 0, reserved_minor: 0, available_minor: 0 } });
  api.restaurantWalletTransactions.mockResolvedValue({ data: [], meta } as never);
  api.walletTopUps.mockResolvedValue({ data: [], meta } as never);
  api.restaurantWalletSummary.mockImplementation(async (businessId, period) => ({
    business_id: businessId,
    period: { start: period.period_start, end: period.period_end, semantics: '[start,end)' },
    currency: 'PKR',
    net_topups_received: rs(totals[`${businessId}|${period.period_start}`] ?? 0),
    net_commissions_collected: rs(0),
  }));
});
afterEach(cleanup);

describe('Wallet period totals caching', () => {
  it('keys totals by restaurant and period boundaries, so neither another restaurant nor another period is ever shown', async () => {
    const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    const ui = (businessId: string, period: typeof OCT) => (
      <QueryClientProvider client={client}><MemoryRouter><RestaurantWalletTab businessId={businessId} period={period} /></MemoryRouter></QueryClientProvider>
    );
    const view = render(ui('biz-1', OCT));
    await waitFor(() => expect(screen.getByTestId('wallet-period-topups').textContent).toBe('Rs. 111.00'));

    view.rerender(ui('biz-1', NOV));
    await waitFor(() => expect(screen.getByTestId('wallet-period-topups').textContent).toBe('Rs. 222.00'));
    expect(screen.getByTestId('wallet-period-label').textContent).toBe('November');

    view.rerender(ui('biz-2', OCT));
    await waitFor(() => expect(screen.getByTestId('wallet-period-topups').textContent).toBe('Rs. 999.00'));

    // Back to a combination already loaded: shown at once from its own cache entry (no loading, never another restaurant's).
    view.rerender(ui('biz-1', OCT));
    expect(screen.getByTestId('wallet-period-topups').textContent).toBe('Rs. 111.00');
    expect(screen.queryByLabelText('Loading period totals')).toBeNull();

    expect(client.getQueryData(['admin-restaurant-wallet-summary', 'biz-1', OCT.period_start, OCT.period_end])).toBeTruthy();
    expect(client.getQueryData(['admin-restaurant-wallet-summary', 'biz-2', OCT.period_start, OCT.period_end])).toBeTruthy();
    expect(client.getQueryData(['admin-restaurant-wallet-summary', 'biz-1', NOV.period_start, NOV.period_end])).toBeTruthy();
    // Every request names its own restaurant and period (a background revalidation of a cached entry may repeat one).
    expect(new Set(api.restaurantWalletSummary.mock.calls.map(([id, p]) => `${id}|${p.period_start}|${p.period_end}`))).toEqual(new Set([
      'biz-1|2026-10-01T00:00:00.000Z|2026-11-01T00:00:00.000Z',
      'biz-1|2026-11-01T00:00:00.000Z|2026-12-01T00:00:00.000Z',
      'biz-2|2026-10-01T00:00:00.000Z|2026-11-01T00:00:00.000Z',
    ]));
  });

  it('shows a loading state until the server totals arrive', async () => {
    let resolve!: (value: Awaited<ReturnType<typeof api.restaurantWalletSummary>>) => void;
    api.restaurantWalletSummary.mockReturnValueOnce(new Promise((r) => { resolve = r; }));
    render(<QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}><MemoryRouter><RestaurantWalletTab businessId="biz-1" period={OCT} /></MemoryRouter></QueryClientProvider>);

    expect(await screen.findByLabelText('Loading period totals')).toBeTruthy();
    resolve({ business_id: 'biz-1', period: { start: OCT.period_start, end: OCT.period_end, semantics: '[start,end)' }, currency: 'PKR', net_topups_received: rs(500), net_commissions_collected: rs(100) });
    await waitFor(() => expect(screen.getByTestId('wallet-period-commissions').textContent).toBe('Rs. 1.00'));
  });
});
