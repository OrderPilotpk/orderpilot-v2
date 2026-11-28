// @vitest-environment jsdom
import { afterEach, describe, expect, it, vi } from 'vitest';
import { cleanup, render } from '@testing-library/react';
import { MemoryRouter } from 'react-router-dom';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';

vi.mock('../store/workspace.store', () => ({
  useWorkspaceStore: () => ({ currentUser: { role: 'owner', name: 'Ayesha Khan' }, currentWorkspace: { id: 'w1', name: 'Burger Barn', whatsappConnected: true } }),
}));
vi.mock('../store/ui.store', () => ({ useUIStore: (selector: (s: unknown) => unknown) => selector({ openOrderDetail: vi.fn() }) }));
vi.mock('../hooks/useOrders', () => ({ useOrders: () => ({ orders: [], isLoading: false, error: null }) }));
vi.mock('../hooks/useInbox', () => ({ useInbox: () => ({ conversations: [] }) }));
vi.mock('../hooks/useAnalytics', () => ({
  useAnalytics: () => ({
    data: { revenue_today: { amount: 1200, change_pct: 5 }, orders_today: { count: 4 }, customers_today: { count: 3 } },
    isLoading: false, error: null, refetch: vi.fn(), roleForbidden: false,
  }),
}));
vi.mock('../api/orders.api', () => ({ ordersApi: { getActiveOrdersCount: vi.fn().mockResolvedValue(2) } }));
vi.mock('../api/conversations.api', () => ({ conversationsApi: { getConversations: vi.fn().mockResolvedValue([]) } }));

import { RestaurantDashboard } from '../features/dashboard/RestaurantDashboard';

afterEach(() => cleanup());

describe('Overview figures: a valid definition list', () => {
  it('holds only dt and dd (grouped in plain divs): no paragraph or other element inside a group', () => {
    const { container } = render(
      <QueryClientProvider client={new QueryClient()}><MemoryRouter><RestaurantDashboard /></MemoryRouter></QueryClientProvider>,
    );
    const lists = Array.from(container.querySelectorAll('dl'));
    expect(lists.length).toBeGreaterThan(0);
    for (const dl of lists) {
      for (const child of Array.from(dl.children)) {
        if (child.tagName === 'DIV') {
          for (const inner of Array.from(child.children)) expect(['DT', 'DD']).toContain(inner.tagName);
        } else {
          expect(['DT', 'DD']).toContain(child.tagName);
        }
      }
    }
  });
});
