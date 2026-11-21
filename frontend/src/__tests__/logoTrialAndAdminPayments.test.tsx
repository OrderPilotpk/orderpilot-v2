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

describe('admin is told about restaurant payments', () => {
  beforeEach(() => {
    useWorkspaceStore.setState({ currentUser: { id: 'a', name: 'Admin', email: 'a@x.com', role: 'owner', is_superadmin: true } as any });
  });

  it('shows how many payments are waiting as a badge on Finance, linking straight to them', async () => {
    vi.spyOn(superAdminApi, 'getNotifications').mockResolvedValue(notifications([payment('1'), payment('2')], 7));
    render(<AdminSidebar />, { wrapper: wrapper(newClient()) });

    const badge = await screen.findByLabelText('7 waiting');
    expect(badge.textContent).toBe('7');
    expect(screen.getByRole('link', { name: /Finance/ }).getAttribute('href')).toBe('/admin/finance?section=payments');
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
