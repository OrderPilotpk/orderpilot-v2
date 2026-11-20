// @vitest-environment jsdom
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { MemoryRouter, Route, Routes } from 'react-router-dom';

import { RestaurantFinanceProfile } from '../features/superadmin/finance/profile/RestaurantFinanceProfile';
import {
  commercialBillingAdminApi,
  type BusinessDetailResponse,
} from '../features/superadmin/api/commercialBillingAdminApi';

vi.mock('../features/superadmin/finance/payg/PrepaidRestaurantPanel', () => {
  const stub = () => () => null;
  return { WalletPositionSection: stub(), CommissionTermsCard: stub(), AccessSection: stub(), FeaturesSection: stub(), WhatsAppSection: stub(), ContributionSection: stub(), HistorySection: stub() };
});
vi.mock('../features/superadmin/api/commercialBillingAdminApi', async (importOriginal) => {
  const actual = await importOriginal<typeof import('../features/superadmin/api/commercialBillingAdminApi')>();
  return {
    ...actual,
    commercialBillingAdminApi: {
      business: vi.fn(),
      restaurantWallet: vi.fn(),
      accountLimit: vi.fn(),
      orders: vi.fn(),
      order: vi.fn(),
      statement: vi.fn(),
      statements: vi.fn(),
      payments: vi.fn(),
    },
  };
});

const api = vi.mocked(commercialBillingAdminApi);
const money = (minor: number, formatted: string) => ({ minor, formatted, currency: 'PKR' });

const detail = (freeTrial: { active: boolean; ends_at: string | null; days_remaining: number | null } | undefined, ratePercent: string | null = '8.00%'): BusinessDetailResponse => ({
  business: { id: 'biz-1', name: 'Turkish Hub', slug: 'turkish-hub', currency: 'PKR' },
  billing_status: 'active',
  overview: {
    period: { start: '2026-11-01T00:00:00Z', end: '2026-12-01T00:00:00Z', label: 'November 2026' },
    orders_handled: 1,
    eligible_order_value: money(69000, 'Rs. 690.00'),
    current_fee_rate: { configured: ratePercent !== null, basis_points: ratePercent ? 800 : null, percent: ratePercent, effective_from: '2026-11-12T00:00:00Z' },
    estimated_charges: money(0, 'Rs. 0.00'),
    pricing_explanation: 'explanation',
    free_trial: freeTrial,
    current_week: {
      period: { start: '2026-11-02T00:00:00Z', end: '2026-11-09T00:00:00Z', semantics: '[start,end)' },
      billable_orders: 1, billable_sales: money(69000, 'Rs. 690.00'), gross_fee: money(0, 'Rs. 0.00'),
      adjustments: money(0, 'Rs. 0.00'), estimated_fee: money(0, 'Rs. 0.00'),
    },
    receivables: { amount_due: money(0, 'Rs. 0.00'), overdue: money(0, 'Rs. 0.00'), outstanding_statement_count: 0, overdue_statement_count: 0, next_due_at: null },
  },
  current_pricing_version: null,
  pricing_versions: [],
});

const orderRow = (feeMinor: number) => ({
  id: 'o1', order_number: 'OP-0001', date: '2026-11-06T10:00:00Z', source: 'table_qr', source_label: 'Table QR',
  eligible_value: money(69000, 'Rs. 690.00'), applied_rate: { basis_points: 0, percent: '0.00%' },
  fee: money(feeMinor, feeMinor === 0 ? 'Rs. 0.00' : 'Rs. 55.20'), billing_status: 'charged', exclusion_reason: null, currency: 'PKR',
});

/** The restaurant's profile page (a legacy weekly restaurant, whose orders list sits in the collapsed Activity group until opened). */
async function renderSheet(tab: 'overview' | 'orders') {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
  render(
    <QueryClientProvider client={client}>
      <MemoryRouter initialEntries={['/admin/finance/restaurants/biz-1']}>
        <Routes>
          <Route path="/admin/finance/restaurants/:businessId" element={<RestaurantFinanceProfile businessId="biz-1" />} />
        </Routes>
      </MemoryRouter>
    </QueryClientProvider>,
  );
  if (tab === 'orders') fireEvent.click(await screen.findByRole('button', { name: /Orders and fees/ }));
}

beforeEach(() => {
  api.restaurantWallet.mockResolvedValue({ billing_mode: 'legacy_weekly', is_prepaid: false, wallet: { currency: 'PKR', balance_minor: 0, reserved_minor: 0, available_minor: 0 } });
  api.statements.mockResolvedValue({ data: [], meta: { current_page: 1, last_page: 1, per_page: 20, total: 0 } } as any);
  (globalThis as any).ResizeObserver = class { observe() {} unobserve() {} disconnect() {} };
  api.accountLimit.mockResolvedValue({ configured: false, account_limit: null, state: 'not_configured', restriction: { state: 'unrestricted', is_restricted: false, new_billable_orders_allowed: true, restricted_at: null, reason: null, restricted_by_id: null }, exposure: { amount_minor: 0, currency: 'PKR' }, breakdown: { finalized_outstanding_minor: 0, unbilled_fee_minor: 0, unbilled_adjustments_minor: 0, unbilled_accrued_minor: 0 }, remaining_headroom_minor: null, over_limit_minor: null, other_currency_exposure: [] } as any);
  api.orders.mockResolvedValue({ data: [orderRow(0)], meta: { current_page: 1, last_page: 1, per_page: 20, total: 1 } } as any);
});
afterEach(() => {
  cleanup();
  vi.clearAllMocks();
});

describe('admin restaurant billing panel for a restaurant on its free trial', () => {
  it('says clearly that the restaurant is on a free trial, why fees are zero, and what happens after', async () => {
    api.business.mockResolvedValue(detail({ active: true, ends_at: '2026-11-11T00:00:00Z', days_remaining: 5 }));
    await renderSheet('overview');

    const notice = await screen.findByTestId('free-trial-notice');
    expect(notice.textContent).toContain('This restaurant is on a free trial');
    expect(notice.textContent).toContain('5 days left');
    expect(notice.textContent).toContain('does not charge anything during the trial');
    expect(notice.textContent).toContain('not a billing mistake');
    expect(notice.textContent).toContain('8.00% of eligible order value');
    expect(notice.textContent).toContain('start after the trial ends');
    expect(screen.getByTestId('free-trial-badge').textContent).toContain('Free Trial');
  });

  it('shows the fee rate as "Free trial (no fee), then 8.00%" instead of a bare rate', async () => {
    api.business.mockResolvedValue(detail({ active: true, ends_at: '2026-11-11T00:00:00Z', days_remaining: 5 }));
    await renderSheet('overview');

    expect((await screen.findByTestId('detail-fee-rate')).textContent).toBe('Free trial (no fee), then 8.00%');
  });

  it('copes with a fee rate that is not set yet, and with the last day', async () => {
    api.business.mockResolvedValue(detail({ active: true, ends_at: null, days_remaining: 1 }, null));
    await renderSheet('overview');

    const notice = await screen.findByTestId('free-trial-notice');
    expect(notice.textContent).toContain('1 day left');
    expect(notice.textContent).toContain('once a fee rate is set');
    expect(screen.getByTestId('detail-fee-rate').textContent).toBe('Free trial (no fee)');
  });

  it('is shown on the Orders tab too, where the zero fee actually looks odd, with a tag on each zero-fee order', async () => {
    api.business.mockResolvedValue(detail({ active: true, ends_at: '2026-11-11T00:00:00Z', days_remaining: 5 }));
    await renderSheet('orders');

    expect(await screen.findByTestId('free-trial-notice')).toBeTruthy();
    expect((await screen.findByTestId('order-free-trial-tag')).textContent).toBe('Free trial: no fee');
    expect(screen.getByText('0.00%')).toBeTruthy();
  });

  it('does not tag an order that really was charged', async () => {
    api.business.mockResolvedValue(detail({ active: true, ends_at: '2026-11-11T00:00:00Z', days_remaining: 5 }));
    api.orders.mockResolvedValue({ data: [orderRow(5520)], meta: { current_page: 1, last_page: 1, per_page: 20, total: 1 } } as any);
    await renderSheet('orders');

    await screen.findByText('OP-0001');
    expect(screen.queryByTestId('order-free-trial-tag')).toBeNull();
  });
});

describe('admin restaurant billing panel for a restaurant that is not on a trial', () => {
  it('shows no trial wording and the plain fee rate, exactly as before', async () => {
    api.business.mockResolvedValue(detail({ active: false, ends_at: null, days_remaining: null }));
    await renderSheet('overview');

    expect((await screen.findByTestId('detail-fee-rate')).textContent).toBe('8.00%');
    expect(screen.queryByTestId('free-trial-notice')).toBeNull();
    expect(screen.queryByTestId('free-trial-badge')).toBeNull();
  });

  it('shows no trial wording when the server sends no trial information at all', async () => {
    api.business.mockResolvedValue(detail(undefined));
    api.orders.mockResolvedValue({ data: [orderRow(0)], meta: { current_page: 1, last_page: 1, per_page: 20, total: 1 } } as any);
    await renderSheet('orders');

    await waitFor(() => expect(screen.getByText('OP-0001')).toBeTruthy());
    expect(screen.queryByTestId('free-trial-notice')).toBeNull();
    expect(screen.queryByTestId('order-free-trial-tag')).toBeNull();
  });
});
