// @vitest-environment jsdom
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { act, cleanup, render } from '@testing-library/react';
import { MemoryRouter } from 'react-router-dom';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import type { Order } from '../types';

vi.mock('sonner', () => ({ toast: { success: vi.fn(), error: vi.fn() } }));

import { queryClient as appQueryClient } from '../app/providers';
import { ordersApi } from '../api/orders.api';
import { conversationsApi } from '../api/conversations.api';
import { soundAlertService } from '../services/soundAlert.service';
import { useWorkspaceStore } from '../store/workspace.store';
import { useUIStore } from '../store/ui.store';
import { OrderAlertCenter } from '../features/alerts/OrderAlertCenter';
import { NotificationPopover, withinOrdersLimit } from '../components/layout/NotificationPopover';
import { NotificationsModal } from '../components/layout/NotificationsModal';
import { OrderDetailDrawer } from '../features/orders/OrderDetailDrawer';

/**
 * QA-PERF-1: the orders list used to be polled by up to five hooks on every page (limit 100 from the alert center and the always
 * mounted order drawer, limit 20 from the bell and the notifications modal). The alert center now owns the one poll; the others read
 * its cache. The alert must not get slower: every 3 s on screen, every 5 s in a background tab.
 */
let visibility: DocumentVisibilityState = 'visible';
let getOrders: ReturnType<typeof vi.spyOn>;

function setVisibility(next: DocumentVisibilityState) {
  visibility = next;
  // A real browser's visibilitychange bubbles from the document to the window, where TanStack's focus manager listens.
  document.dispatchEvent(new Event('visibilitychange', { bubbles: true }));
}

const advance = async (ms: number) => {
  await act(async () => {
    await vi.advanceTimersByTimeAsync(ms);
  });
};

function mountShell() {
  // Same defaults as the app (refetchOnWindowFocus off globally, 5 min staleTime), no retries.
  const client = new QueryClient({ defaultOptions: { ...appQueryClient.getDefaultOptions(), queries: { ...appQueryClient.getDefaultOptions().queries, retry: false } } });

  return render(
    <QueryClientProvider client={client}>
      <MemoryRouter>
        <NotificationPopover />
        <NotificationsModal />
        <OrderAlertCenter />
        <OrderDetailDrawer />
      </MemoryRouter>
    </QueryClientProvider>
  );
}

beforeEach(() => {
  vi.useFakeTimers();
  visibility = 'visible';
  Object.defineProperty(document, 'visibilityState', { configurable: true, get: () => visibility });
  Object.defineProperty(document, 'hidden', { configurable: true, get: () => visibility === 'hidden' });
  useWorkspaceStore.setState({
    currentWorkspace: { ...useWorkspaceStore.getState().currentWorkspace, id: 'biz_poll', vertical: 'restaurant' },
    currentUser: { ...useWorkspaceStore.getState().currentUser, role: 'staff' },
  } as any);
  useUIStore.setState({ selectedOrderId: null, orderDetailOpen: false } as any);
  getOrders = vi.spyOn(ordersApi, 'getOrders').mockResolvedValue([]);
  vi.spyOn(ordersApi, 'getOrderById').mockResolvedValue(undefined);
  vi.spyOn(conversationsApi, 'getPaginatedConversations').mockResolvedValue({ data: [], meta: { current_page: 1, per_page: 50, total: 0, last_page: 1 } });
  vi.spyOn(soundAlertService, 'playAlert').mockResolvedValue('played');
  vi.spyOn(soundAlertService, 'isEnabled').mockReturnValue(true);
});

afterEach(() => {
  cleanup();
  vi.useRealTimers();
  vi.restoreAllMocks();
});

describe('one orders poll per page', () => {
  it('the bell, the notifications modal and the closed drawer add no request stream: one limit=100 list every 3 s', async () => {
    mountShell();
    await advance(0);
    const initial = getOrders.mock.calls.length;
    await advance(30_000);

    const calls: Array<{ limit?: number; includeActive?: boolean } | undefined> = getOrders.mock.calls.map((args: unknown[]) => args[0]);
    expect(initial).toBe(1);
    expect(calls.every((p) => p?.limit === 100 && p?.includeActive === true)).toBe(true);
    expect(calls.some((p) => p?.limit === 20)).toBe(false);
    // 30 s at 3 s = 10 polls after the first load (two pollers at 3 s and 5 s used to give 17 or more).
    expect(calls.length - initial).toBe(10);
    // The closed drawer does not poll its own order either.
    expect(ordersApi.getOrderById).not.toHaveBeenCalled();
  });

  it('a background tab still polls every 5 s (the alert keeps ringing), and coming back fetches the list once, not once per hook', async () => {
    mountShell();
    await advance(0);

    setVisibility('hidden');
    await advance(0);
    const hiddenStart = getOrders.mock.calls.length;
    await advance(30_000);
    expect(getOrders.mock.calls.length - hiddenStart).toBe(6);

    const beforeReturn = getOrders.mock.calls.length;
    setVisibility('visible');
    await advance(100);
    expect(getOrders.mock.calls.length - beforeReturn).toBe(1);
  });
});

describe('the bell keeps what it always listed', () => {
  const order = (id: string, status: Order['status']) => ({ id, status } as Order);

  it('every open order plus the newest 20 finished ones, cut from the shared newest-first list', () => {
    const list = [order('a', 'new'), ...Array.from({ length: 30 }, (_, i) => order(`f${i}`, i % 2 ? 'completed' : 'cancelled')), order('b', 'preparing')];
    const kept = withinOrdersLimit(list, 20).map((o) => o.id);

    expect(kept).toEqual(['a', ...Array.from({ length: 20 }, (_, i) => `f${i}`), 'b']);
  });
});
