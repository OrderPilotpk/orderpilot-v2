// @vitest-environment jsdom
import { renderHook, waitFor } from '@testing-library/react';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { useOrders } from '../hooks/useOrders';
import { ordersApi } from '../api/orders.api';
import { useWorkspaceStore } from '../store/workspace.store';
import React from 'react';

vi.mock('../api/orders.api', () => ({
  ordersApi: {
    getOrders: vi.fn(),
  },
}));

const mockOrdersApi = vi.mocked(ordersApi);

const createWrapper = () => {
  const queryClient = new QueryClient({
    defaultOptions: {
      queries: {
        retry: false,
      },
    },
  });
  return ({ children }: { children: React.ReactNode }) => (
    <QueryClientProvider client={queryClient}>{children}</QueryClientProvider>
  );
};

describe('Orders Auto-Refresh Policy', () => {
  beforeEach(() => {
    vi.clearAllMocks();
    useWorkspaceStore.setState({
      currentWorkspace: {
        id: 'biz-1',
        name: 'Karachi Diner',
        slug: 'karachi-diner',
        vertical: 'restaurant',
        city: 'Karachi',
        area: 'Clifton',
        address: 'Main Blvd',
        phone: '03001234567',
        whatsappPhone: '03001234567',
        whatsappConnected: true,
        currency: 'PKR',
        timezone: 'Asia/Karachi',
      },
      currentUser: {
        id: 'usr-1',
        name: 'Chef Ali',
        email: 'chef@karachidiner.com',
        role: 'operator',
        avatarUrl: '',
        is_superadmin: false,
      },
    });
    mockOrdersApi.getOrders.mockResolvedValue({
      orders: [],
      total: 0,
      page: 1,
      limit: 20,
      totalPages: 1,
    } as any);
  });

  afterEach(() => {
    vi.restoreAllMocks();
  });

  it('uses date bounds as distinct query identities', async () => {
    Object.defineProperty(document, 'visibilityState', {
      configurable: true,
      value: 'visible',
    });

    const { result, rerender } = renderHook(({ startDate }) => useOrders({ startDate, endDate: '2026-10-07' }), {
      wrapper: createWrapper(),
      initialProps: { startDate: '2026-10-01' },
    });

    await waitFor(() => {
      expect(result.current.isLoading).toBe(false);
    });

    expect(mockOrdersApi.getOrders).toHaveBeenCalledTimes(1);
    expect(mockOrdersApi.getOrders).toHaveBeenLastCalledWith(expect.objectContaining({ startDate: '2026-10-01', endDate: '2026-10-07' }));

    rerender({ startDate: '2026-10-02' });
    await waitFor(() => expect(mockOrdersApi.getOrders).toHaveBeenCalledTimes(2));
    expect(mockOrdersApi.getOrders).toHaveBeenLastCalledWith(expect.objectContaining({ startDate: '2026-10-02', endDate: '2026-10-07' }));
  });

  it('registers visibilitychange event and cleans up on unmount', () => {
    const addEventListenerSpy = vi.spyOn(document, 'addEventListener');
    const removeEventListenerSpy = vi.spyOn(document, 'removeEventListener');

    const { unmount } = renderHook(() => useOrders(), {
      wrapper: createWrapper(),
    });

    expect(addEventListenerSpy).toHaveBeenCalledWith(
      'visibilitychange',
      expect.any(Function)
    );

    unmount();

    expect(removeEventListenerSpy).toHaveBeenCalledWith(
      'visibilitychange',
      expect.any(Function)
    );
  });
});
