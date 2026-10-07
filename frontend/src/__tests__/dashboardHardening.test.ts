import { describe, it, expect, beforeEach, vi } from 'vitest';
import { queryClient } from '../app/providers';
import { useWorkspaceStore } from '../store/workspace.store';
import { useNotificationStore } from '../store/notification.store';
import { useUIStore } from '../store/ui.store';
import { useDateFilterStore } from '../store/dateFilter.store';
import { analyticsApi } from '../api/analytics.api';
import { ordersApi } from '../api/orders.api';
import { HeaderDateFilter } from '../components/layout/HeaderDateFilter';
import * as router from 'react-router-dom';

vi.mock('react-router-dom', async () => {
  const actual = await vi.importActual<typeof router>('react-router-dom');
  return {
    ...actual,
    useLocation: vi.fn(),
  };
});

describe('Dashboard Hardening Frontend Tests', () => {
  let localStorageMock: Record<string, string> = {};

  beforeEach(() => {
    localStorageMock = {};
    vi.stubGlobal('localStorage', {
      getItem: (key: string) => localStorageMock[key] ?? null,
      setItem: (key: string, value: string) => {
        localStorageMock[key] = value;
      },
      removeItem: (key: string) => {
        delete localStorageMock[key];
      },
      clear: () => {
        localStorageMock = {};
      },
    });

    queryClient.clear();
    useNotificationStore.getState().resetStore();
    useUIStore.setState({
      orderDetailOpen: false,
      selectedOrderId: null,
      customerDetailOpen: false,
      selectedCustomerId: null,
    });
    vi.restoreAllMocks();
  });

  it('1. Logout / ClearAuth purges tenant-sensitive React Query cache and drawer state', () => {
    // Populate query cache for Tenant A
    queryClient.setQueryData(['orders', 'biz_A', 5], [{ id: 'order_1', total: 1500 }]);
    queryClient.setQueryData(['analytics-overview', 'biz_A', 'today'], { revenueToday: 1500 });
    useUIStore.getState().openOrderDetail('order_1');

    expect(queryClient.getQueryData(['orders', 'biz_A', 5])).toBeDefined();
    expect(useUIStore.getState().orderDetailOpen).toBe(true);

    // Act: logout / clearAuth
    useWorkspaceStore.getState().clearAuth();

    // Assert: Cache and drawers are completely wiped
    expect(queryClient.getQueryData(['orders', 'biz_A', 5])).toBeUndefined();
    expect(queryClient.getQueryData(['analytics-overview', 'biz_A', 'today'])).toBeUndefined();
    expect(useUIStore.getState().orderDetailOpen).toBe(false);
    expect(useUIStore.getState().selectedOrderId).toBeNull();
  });

  it('2. Account A -> logout -> Account B cannot access Account A cached data', () => {
    // Account A login & cache population
    useWorkspaceStore.setState({
      currentWorkspace: {
        id: 'biz_account_A',
        name: 'Account A Diner',
        slug: 'account-a-diner',
        vertical: 'restaurant',
        currency: 'PKR',
        timezone: 'Asia/Karachi',
        city: 'Karachi',
        area: 'Clifton',
        address: '123 Main St',
        phone: '+923001234567',
        whatsappPhone: '+923001234567',
        whatsappConnected: true,
      },
    });
    queryClient.setQueryData(['orders', 'biz_account_A', 5], [{ id: 'order_secret_A', total: 9999 }]);

    // Account A logs out
    useWorkspaceStore.getState().clearAuth();

    // Account B logs in
    useWorkspaceStore.setState({
      currentWorkspace: {
        id: 'biz_account_B',
        name: 'Account B Cafe',
        slug: 'account-b-cafe',
        vertical: 'restaurant',
        currency: 'PKR',
        timezone: 'Asia/Karachi',
        city: 'Lahore',
        area: 'Gulberg',
        address: '456 Mall Rd',
        phone: '+923007654321',
        whatsappPhone: '+923007654321',
        whatsappConnected: true,
      },
    });

    // Verify Account B query cache has NO data from Account A
    const accountBOrders = queryClient.getQueryData(['orders', 'biz_account_B', 5]);
    const accountAOrders = queryClient.getQueryData(['orders', 'biz_account_A', 5]);

    expect(accountBOrders).toBeUndefined();
    expect(accountAOrders).toBeUndefined();
  });

  it('3. Notifications are tenant-scoped and cleared on account reset', () => {
    localStorage.setItem('orderpilot_business_id', 'biz_1');
    const notifStore = useNotificationStore.getState();

    // Sync order for biz_1
    notifStore.syncNotificationsFromOrders([
      {
        id: 'ord_1',
        orderNumber: 'OP-1001',
        customerName: 'Secret Customer',
        total: 2500,
        status: 'new',
        createdAt: new Date().toISOString(),
        customerPhone: '03001234567',
        fulfillmentType: 'delivery',
        paymentMethod: 'cod',
        paymentStatus: 'pending',
        items: [],
        subtotal: 2500,
        deliveryFee: 0,
        discount: 0,
        customerId: 'cust_1',
        deliveryAddress: 'Test Address',
        area: 'Test Area',
        source: 'whatsapp_ai',
      } as any,
    ]);

    const biz1Notifications = useNotificationStore.getState().notifications;
    expect(biz1Notifications.length).toBe(1);
    expect(localStorageMock['orderpilot_notifications_store_biz_1']).toBeDefined();

    // Reset / switch tenant
    useNotificationStore.getState().resetStore();

    expect(useNotificationStore.getState().notifications.length).toBe(0);
    expect(localStorageMock['orderpilot_notifications_store_biz_1']).toBeUndefined();
  });

  it('4. Analytics 500 error propagates truthfully without returning fake 0s or fake 100% AI', async () => {
    global.fetch = vi.fn().mockResolvedValue({
      ok: false,
      status: 500,
      statusText: 'Internal Server Error',
      json: async () => ({ message: 'Database connection failed' }),
    } as any);

    await expect(analyticsApi.getOverview({ preset: 'today' })).rejects.toThrow();
  });

  it('5. Analytics 403 Forbidden produces permission error and signals unavailable state', async () => {
    global.fetch = vi.fn().mockResolvedValue({
      ok: false,
      status: 403,
      statusText: 'Forbidden',
      json: async () => ({ message: 'Forbidden: Operator role cannot access financial analytics' }),
    } as any);

    let errorCaught: any = null;
    try {
      await analyticsApi.getOverview({ preset: 'today' });
    } catch (err) {
      errorCaught = err;
    }

    expect(errorCaught).toBeDefined();
    // Verify error signature matches RestaurantDashboard's isAnalyticsForbidden detector
    const isAnalyticsForbidden = Boolean(
      errorCaught?.status === 403 ||
      errorCaught?.response?.status === 403 ||
      errorCaught?.message?.includes('403') ||
      errorCaught?.message?.toLowerCase()?.includes('forbidden') ||
      errorCaught?.message?.toLowerCase()?.includes('unauthorized')
    );
    expect(isAnalyticsForbidden).toBe(true);
  });

  it('6. Orders API failure triggers error state and does not collapse to genuine empty state', async () => {
    global.fetch = vi.fn().mockResolvedValue({
      ok: false,
      status: 503,
      statusText: 'Service Unavailable',
      json: async () => ({ message: 'Order microservice unavailable' }),
    } as any);

    let errorOccurred = false;
    let ordersResult: any = null;
    try {
      ordersResult = await ordersApi.getOrders({ limit: 5 });
    } catch {
      errorOccurred = true;
    }

    // Must throw/error, not falsely return empty array []
    expect(errorOccurred).toBe(true);
    expect(ordersResult).toBeNull();
  });

  it('7. Genuine empty orders response returns empty array without triggering error state', async () => {
    global.fetch = vi.fn().mockResolvedValue({
      ok: true,
      status: 200,
      json: async () => ({ data: [] }),
    } as any);

    const orders = await ordersApi.getOrders({ limit: 5 });
    expect(Array.isArray(orders)).toBe(true);
    expect(orders.length).toBe(0);
  });

  it('8. Orders API correctly passes limit parameter to backend', async () => {
    let capturedUrl = '';
    global.fetch = vi.fn().mockImplementation(async (url: string) => {
      capturedUrl = url;
      return {
        ok: true,
        json: async () => ({ data: [] }),
      } as any;
    });

    await ordersApi.getOrders({ limit: 5 });
    expect(capturedUrl).toContain('/restaurant/orders?limit=5');
  });

  it('8a. Orders API passes selected date bounds to the backend', async () => {
    let capturedUrl = '';
    global.fetch = vi.fn().mockImplementation(async (url: string) => {
      capturedUrl = url;
      return { ok: true, json: async () => ({ data: [] }) } as any;
    });

    await ordersApi.getOrders({ startDate: '2026-10-01', endDate: '2026-10-07' });

    expect(capturedUrl).toContain('start_date=2026-10-01');
    expect(capturedUrl).toContain('end_date=2026-10-07');
  });

  it('9. Date filter is scoped and custom range normalizes start <= end', () => {
    const { setCustomRange, getFilter } = useDateFilterStore.getState();

    // Intentionally pass end before start
    setCustomRange('2026-09-30', '2026-09-01', 'analytics');

    const filter = getFilter('analytics');
    expect(filter.startDate).toBe('2026-09-01');
    expect(filter.endDate).toBe('2026-09-30');
  });

  it('10. HeaderDateFilter renders nothing on "/" and "/dashboard" to keep Dashboard KPIs Today-scoped', () => {
    const useLocationMock = vi.mocked(router.useLocation);

    // Test route "/"
    useLocationMock.mockReturnValue({
      pathname: '/',
      search: '',
      hash: '',
      state: null,
      key: 'default',
    });
    expect(HeaderDateFilter()).toBeNull();

    // Test route "/dashboard"
    useLocationMock.mockReturnValue({
      pathname: '/dashboard',
      search: '',
      hash: '',
      state: null,
      key: 'dashboard',
    });
    expect(HeaderDateFilter()).toBeNull();
  });
});
