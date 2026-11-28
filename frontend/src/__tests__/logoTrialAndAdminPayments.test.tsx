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
import { superAdminApi, type PendingPaymentNotification, type PendingWalletTopUpNotification } from '../api/superadmin.api';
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

const topUp = (id: string, business = 'Turkish Hub', amount = 'Rs. 12,500'): PendingWalletTopUpNotification => ({
  id, business_id: `biz-${id}`, business_name: business, amount_minor: 1250000, amount_formatted: amount, currency: 'PKR',
  payment_method: 'easypaisa', reference: `REF-${id}`, submitted_at: '2026-11-06T10:00:00Z',
});

const notifications = (items: PendingWalletTopUpNotification[], count = items.length) => ({ pending_wallet_topups: { count, items } });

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

describe('admin is told about wallet top-ups, and no longer about weekly payments', () => {
  beforeEach(() => {
    useWorkspaceStore.setState({ currentUser: { id: 'a', name: 'Admin', email: 'a@x.com', role: 'owner', is_superadmin: true } as any });
  });

  it('shows how many top-ups are waiting as a badge on Finance, linking straight to them', async () => {
    vi.spyOn(superAdminApi, 'getNotifications').mockResolvedValue(notifications([topUp('1'), topUp('2')], 7));
    render(<AdminSidebar />, { wrapper: wrapper(newClient()) });

    const badge = await screen.findByLabelText('7 waiting');
    expect(badge.textContent).toBe('7');
    expect(screen.getByRole('link', { name: /Finance/ }).getAttribute('href')).toBe('/admin/finance?section=wallets');
  });

  it('shows no badge when nothing is waiting', async () => {
    vi.spyOn(superAdminApi, 'getNotifications').mockResolvedValue(notifications([]));
    render(<AdminSidebar />, { wrapper: wrapper(newClient()) });

    await waitFor(() => expect(superAdminApi.getNotifications).toHaveBeenCalled());
    expect(screen.queryByLabelText(/waiting/)).toBeNull();
    expect(screen.getByRole('link', { name: /Finance/ }).getAttribute('href')).toBe('/admin/finance');
  });

  it('ignores weekly payment claims that an API may still send: no badge, no pop-up, no dashboard panel', async () => {
    const client = newClient();
    const legacyOnly = { pending_payments: { count: 4, items: [payment('1'), payment('2')] } };
    const spy = vi.spyOn(superAdminApi, 'getNotifications').mockResolvedValue(legacyOnly as any);
    const { result } = renderHook(() => useAdminNotifications({ announce: true }), { wrapper: wrapper(client) });
    await waitFor(() => expect(spy).toHaveBeenCalled());
    expect(result.current).not.toHaveProperty('pendingPaymentCount');
    expect(result.current.pendingWalletTopUpCount).toBe(0);
    spy.mockResolvedValue({ pending_payments: { count: 5, items: [payment('3'), payment('1')] } } as any);
    await act(async () => { await client.invalidateQueries({ queryKey: ['admin-notifications'] }); });
    expect(toast.info).not.toHaveBeenCalled();

    cleanup();
    render(<AdminSidebar />, { wrapper: wrapper(newClient()) });
    await waitFor(() => expect(spy).toHaveBeenCalled());
    expect(screen.queryByLabelText(/waiting/)).toBeNull();
    cleanup();

    vi.spyOn(superadminHooks, 'useSuperAdminOverview').mockReturnValue({
      data: { kpis: {}, trial_alerts: [], businesses_by_type: {}, growth_trend: [], platform_activity: [], recent_businesses: [] },
      isLoading: false,
    } as any);
    vi.spyOn(superadminHooks, 'useSuperAdminHealth').mockReturnValue({ data: null } as any);
    render(<DashboardPage />, { wrapper: wrapper(newClient()) });
    await waitFor(() => expect(spy.mock.calls.length).toBeGreaterThan(2));
    expect(screen.queryByTestId('pending-payments-panel')).toBeNull();
  });
});
