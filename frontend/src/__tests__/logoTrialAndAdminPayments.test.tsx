// @vitest-environment jsdom
import React from 'react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { act, cleanup, fireEvent, render, renderHook, screen, waitFor } from '@testing-library/react';
import { MemoryRouter } from 'react-router-dom';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { toast } from 'sonner';

import { BusinessLogoImage } from '../components/shared/BusinessLogoImage';
import { AdminSidebar } from '../features/superadmin/components/AdminSidebar';
import { DashboardPage } from '../features/superadmin/pages/DashboardPage';
import { BillingUsageSettings } from '../features/settings/components/BillingUsageSettings';
import { commercialBillingApi, type CommercialOverview } from '../features/settings/api/commercialBillingApi';
import { superAdminApi, type PendingPaymentNotification } from '../api/superadmin.api';
import { useAdminNotifications } from '../hooks/useAdminNotifications';
import * as superadminHooks from '../hooks/useSuperAdmin';
import { useWorkspaceStore, defaultWorkspace } from '../store/workspace.store';

vi.mock('sonner', () => ({ toast: { info: vi.fn(), success: vi.fn(), error: vi.fn() } }));
vi.mock('recharts', () => ({
  ResponsiveContainer: ({ children }: any) => <div>{children}</div>,
  LineChart: () => null, Line: () => null, XAxis: () => null, YAxis: () => null, CartesianGrid: () => null,
  Tooltip: () => null, PieChart: () => null, Pie: () => null, Cell: () => null, BarChart: () => null, Bar: () => null, Legend: () => null,
}));
vi.mock('../features/superadmin/api/commercialBillingAdminApi', () => ({
  commercialBillingAdminApi: { overview: vi.fn().mockResolvedValue({ net_revenue: { formatted: 'Rs. 0' } }) },
}));

const payment = (id: string, business = 'Turkish Hub', amount = 'Rs. 12,500'): PendingPaymentNotification => ({
  id, business_id: `biz-${id}`, business_name: business, amount_minor: 1250000, amount_formatted: amount,
  payment_method: 'easypaisa', external_reference: `REF-${id}`, submitted_at: '2026-11-06T10:00:00Z',
});

const notifications = (items: PendingPaymentNotification[], count = items.length) => ({ pending_payments: { count, items } });

function wrapper(client: QueryClient) {
  return ({ children }: { children: React.ReactNode }) => (
    <QueryClientProvider client={client}>
      <MemoryRouter>{children}</MemoryRouter>
    </QueryClientProvider>
  );
}

const newClient = () => new QueryClient({ defaultOptions: { queries: { retry: false } } });

afterEach(() => {
  cleanup();
  vi.restoreAllMocks();
  vi.clearAllMocks();
});

describe('business logo', () => {
  it('shows the fallback instead of a broken image when the logo fails to load', () => {
    const { container } = render(
      <BusinessLogoImage src="https://api/x/logo.png" alt="Turkish Hub" fallback={<span data-testid="fallback">icon</span>} />,
    );
    const img = container.querySelector('img')!;
    expect(img.getAttribute('src')).toBe('https://api/x/logo.png');

    fireEvent.error(img);

    expect(container.querySelector('img')).toBeNull();
    expect(screen.getByTestId('fallback')).toBeTruthy();
  });

  it('shows the fallback when there is no logo, and tries a newly uploaded logo afresh', () => {
    const { container, rerender } = render(<BusinessLogoImage src={null} alt="x" fallback={<span data-testid="fallback">icon</span>} />);
    expect(screen.getByTestId('fallback')).toBeTruthy();

    rerender(<BusinessLogoImage src="https://api/x/new.png?v=1" alt="x" fallback={<span data-testid="fallback">icon</span>} />);
    expect(container.querySelector('img')?.getAttribute('src')).toBe('https://api/x/new.png?v=1');
  });
});

describe('billing screen during the free trial', () => {
  const money = (minor: number) => ({ minor, formatted: `Rs. ${(minor / 100).toFixed(2)}`, currency: 'PKR' });
  const overview = (freeTrial: CommercialOverview['free_trial'], explanation: string): CommercialOverview => ({
    period: { start: '2026-11-01', end: '2026-12-01', label: 'November 2026' },
    orders_handled: 1,
    eligible_order_value: money(69000),
    current_fee_rate: { configured: true, basis_points: 800, percent: '8.00%', effective_from: '2026-01-01' },
    estimated_charges: money(0),
    pricing_explanation: explanation,
    free_trial: freeTrial,
    current_week: {
      period: { start: '2026-11-02', end: '2026-11-09', semantics: '[start,end)' },
      billable_orders: 1, billable_sales: money(69000), gross_fee: money(0), adjustments: money(0), estimated_fee: money(0),
    },
    receivables: { amount_due: money(0), overdue: money(0), outstanding_bill_count: 0, overdue_bill_count: 0, next_due_at: null },
  } as CommercialOverview);

  beforeEach(() => {
    (globalThis as any).ResizeObserver = class { observe() {} unobserve() {} disconnect() {} };
    useWorkspaceStore.setState({ currentWorkspace: { ...defaultWorkspace, id: 'ws-1', name: 'Turkish Hub' } });
    vi.spyOn(commercialBillingApi, 'getOrders').mockResolvedValue({ data: [], meta: { current_page: 1, last_page: 1, per_page: 12, total: 0 } });
    vi.spyOn(commercialBillingApi, 'getStatements').mockResolvedValue({ data: [], meta: { current_page: 1, last_page: 1, per_page: 12, total: 0 } });
    vi.spyOn(commercialBillingApi, 'getPayments').mockResolvedValue({ data: [], meta: { current_page: 1, last_page: 1, per_page: 12, total: 0 } });
    vi.spyOn(commercialBillingApi, 'getReceivingAccounts').mockResolvedValue([] as any);
  });

  it('says "Free Trial: X days remaining" and no fee rate', async () => {
    vi.spyOn(commercialBillingApi, 'getOverview').mockResolvedValue(
      overview({ active: true, ends_at: '2026-11-11T00:00:00Z', days_remaining: 5 }, 'You are on a free trial, so OrderPilot charges no fee during it.'),
    );
    render(<QueryClientProvider client={newClient()}><BillingUsageSettings /></QueryClientProvider>);

    const badge = await screen.findByTestId('free-trial-badge');
    expect(badge.textContent).toBe('Free Trial:5 days remaining');
    expect(screen.queryByText('Current Fee Rate:')).toBeNull();
    expect(screen.queryByText('8.00%')).toBeNull();
    expect(screen.getByText(/charges no fee during it/)).toBeTruthy();
  });

  it('uses the singular for the last day', async () => {
    vi.spyOn(commercialBillingApi, 'getOverview').mockResolvedValue(overview({ active: true, ends_at: null, days_remaining: 1 }, 'trial'));
    render(<QueryClientProvider client={newClient()}><BillingUsageSettings /></QueryClientProvider>);

    expect((await screen.findByTestId('free-trial-badge')).textContent).toContain('1 day remaining');
  });

  it('shows the fee rate as before once the restaurant is not on a trial', async () => {
    vi.spyOn(commercialBillingApi, 'getOverview').mockResolvedValue(
      overview({ active: false, ends_at: null, days_remaining: null }, 'Pay As You Go explanation'),
    );
    render(<QueryClientProvider client={newClient()}><BillingUsageSettings /></QueryClientProvider>);

    await screen.findByText('Current Fee Rate:');
    expect(screen.getByText('8.00%')).toBeTruthy();
    expect(screen.queryByTestId('free-trial-badge')).toBeNull();
  });
});

describe('admin is told about restaurant payments', () => {
  beforeEach(() => {
    useWorkspaceStore.setState({ currentUser: { id: 'a', name: 'Admin', email: 'a@x.com', role: 'owner', is_superadmin: true } as any });
  });

  it('shows how many payments are waiting as a badge on Finance, linking straight to them', async () => {
    vi.spyOn(superAdminApi, 'getNotifications').mockResolvedValue(notifications([payment('1'), payment('2')], 7));
    render(<AdminSidebar />, { wrapper: wrapper(newClient()) });

    const badge = await screen.findByLabelText('7 waiting');
    expect(badge.textContent).toBe('7');
    expect(screen.getByRole('link', { name: /Finance/ }).getAttribute('href')).toBe('/admin/finance?section=legacy&view=payments');
  });

  it('shows no badge when nothing is waiting', async () => {
    vi.spyOn(superAdminApi, 'getNotifications').mockResolvedValue(notifications([]));
    render(<AdminSidebar />, { wrapper: wrapper(newClient()) });

    await waitFor(() => expect(superAdminApi.getNotifications).toHaveBeenCalled());
    expect(screen.queryByLabelText(/waiting/)).toBeNull();
    expect(screen.getByRole('link', { name: /Finance/ }).getAttribute('href')).toBe('/admin/finance');
  });

  it('pops up a message for a payment that arrives later, once, but not for ones already waiting', async () => {
    const client = newClient();
    const spy = vi.spyOn(superAdminApi, 'getNotifications').mockResolvedValue(notifications([payment('old', 'Pizza Place', 'Rs. 500')]));
    const { result } = renderHook(() => useAdminNotifications({ announce: true }), { wrapper: wrapper(client) });
    // wait until the first answer has actually been taken in
    await waitFor(() => expect(result.current.pendingPaymentCount).toBe(1));
    expect(toast.info).not.toHaveBeenCalled();

    spy.mockResolvedValue(notifications([payment('new', 'Turkish Hub', 'Rs. 12,500'), payment('old', 'Pizza Place', 'Rs. 500')]));
    await act(async () => { await client.invalidateQueries({ queryKey: ['admin-notifications'] }); });
    await waitFor(() => expect(toast.info).toHaveBeenCalledTimes(1));
    expect((toast.info as any).mock.calls[0][1].description).toBe('Turkish Hub paid Rs. 12,500 (easypaisa)');

    await act(async () => { await client.invalidateQueries({ queryKey: ['admin-notifications'] }); });
    expect(toast.info).toHaveBeenCalledTimes(1);
  });

  it('does not pop anything up from the places that only read the number', async () => {
    const client = newClient();
    const spy = vi.spyOn(superAdminApi, 'getNotifications').mockResolvedValue(notifications([]));
    renderHook(() => useAdminNotifications(), { wrapper: wrapper(client) });
    await waitFor(() => expect(spy).toHaveBeenCalled());
    spy.mockResolvedValue(notifications([payment('x')]));
    await act(async () => { await client.invalidateQueries({ queryKey: ['admin-notifications'] }); });

    expect(toast.info).not.toHaveBeenCalled();
  });

  it('the dashboard lists who paid what, and hides the panel when nothing is waiting', async () => {
    vi.spyOn(superadminHooks, 'useSuperAdminOverview').mockReturnValue({
      data: { kpis: {}, trial_alerts: [], businesses_by_type: {}, growth_trend: [], platform_activity: [], recent_businesses: [] },
      isLoading: false,
    } as any);
    vi.spyOn(superadminHooks, 'useSuperAdminHealth').mockReturnValue({ data: null } as any);
    const spy = vi.spyOn(superAdminApi, 'getNotifications').mockResolvedValue(notifications([payment('1', 'Turkish Hub', 'Rs. 12,500')], 3));

    const { unmount } = render(<DashboardPage />, { wrapper: wrapper(newClient()) });
    const panel = await screen.findByTestId('pending-payments-panel');
    expect(panel.textContent).toContain('Turkish Hub paid Rs. 12,500');
    expect(panel.textContent).toContain('3 waiting');
    expect(panel.textContent).toContain('and 2 more in Payments');
    unmount();

    spy.mockResolvedValue(notifications([]));
    render(<DashboardPage />, { wrapper: wrapper(newClient()) });
    await waitFor(() => expect(spy).toHaveBeenCalledTimes(2));
    expect(screen.queryByTestId('pending-payments-panel')).toBeNull();
  });
});
