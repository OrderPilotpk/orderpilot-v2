// @vitest-environment jsdom
import React from 'react';
import { describe, it, expect, vi, beforeEach, afterEach } from 'vitest';
import { renderHook, waitFor, cleanup } from '@testing-library/react';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { useOrders } from '../hooks/useOrders';
import { ordersApi } from '../api/orders.api';
import { useWorkspaceStore } from '../store/workspace.store';

// DB-001 / PERF-001: no poll asks the server for an unbounded history.
function wrapper() {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
  return ({ children }: { children: React.ReactNode }) => <QueryClientProvider client={client}>{children}</QueryClientProvider>;
}

beforeEach(() => {
  const store = useWorkspaceStore.getState();
  store.clearAuth();
  store.setBusinesses([{ id: 'biz-1', role: 'owner' }] as any);
  store.setWorkspace({ id: 'biz-1', name: 'Hub', timezone: 'Asia/Karachi' } as any);
  vi.spyOn(ordersApi, 'getOrders').mockResolvedValue([]);
});
afterEach(() => { cleanup(); vi.restoreAllMocks(); });

describe('useOrders default limit', () => {
  it('sends limit 100 plus include-active when the caller gives no limit', async () => {
    renderHook(() => useOrders({ pollingInterval: false }), { wrapper: wrapper() });
    await waitFor(() => expect(ordersApi.getOrders).toHaveBeenCalled());
    expect(ordersApi.getOrders).toHaveBeenCalledWith(expect.objectContaining({ limit: 100, includeActive: true }));
  });

  it('keeps a small explicit limit (notification popover)', async () => {
    renderHook(() => useOrders({ limit: 20, pollingInterval: false }), { wrapper: wrapper() });
    await waitFor(() => expect(ordersApi.getOrders).toHaveBeenCalled());
    expect(ordersApi.getOrders).toHaveBeenCalledWith(expect.objectContaining({ limit: 20, includeActive: true }));
  });

  it('does not add a limit or include-active to a paged or status-filtered request', async () => {
    renderHook(() => useOrders({ page: 2, pollingInterval: false }), { wrapper: wrapper() });
    await waitFor(() => expect(ordersApi.getOrders).toHaveBeenCalled());
    expect(ordersApi.getOrders).toHaveBeenLastCalledWith(expect.objectContaining({ limit: undefined, includeActive: false, page: 2 }));
  });
});
