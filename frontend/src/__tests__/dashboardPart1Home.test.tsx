// @vitest-environment jsdom
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { cleanup, render, screen, within } from '@testing-library/react';
import { MemoryRouter } from 'react-router-dom';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import type { Order } from '../types';
import { buildHomeActions, changeNote } from '../features/dashboard/homeModel';

const mocks = vi.hoisted(() => ({
  orders: [] as unknown[],
  chats: [] as unknown[],
  analytics: undefined as unknown,
  whatsappConnected: true,
  analyticsError: null as unknown,
}));

vi.mock('../store/workspace.store', () => ({
  useWorkspaceStore: () => ({ currentUser: { role: 'owner', name: 'Ayesha Khan' }, currentWorkspace: { id: 'w1', name: 'Burger Barn', whatsappConnected: mocks.whatsappConnected } }),
}));
vi.mock('../store/ui.store', () => ({ useUIStore: (selector: (s: unknown) => unknown) => selector({ openOrderDetail: vi.fn() }) }));
vi.mock('../hooks/useOrders', () => ({ useOrders: () => ({ orders: mocks.orders, isLoading: false, error: null }) }));
vi.mock('../hooks/useInbox', () => ({ useInbox: () => ({ conversations: mocks.chats }) }));
vi.mock('../hooks/useAnalytics', () => ({ useAnalytics: () => ({ data: mocks.analytics, isLoading: false, error: mocks.analyticsError, refetch: vi.fn() }) }));
vi.mock('../api/orders.api', () => ({ ordersApi: { getActiveOrdersCount: vi.fn().mockResolvedValue(2) } }));
vi.mock('../api/conversations.api', () => ({ conversationsApi: { getConversations: vi.fn().mockResolvedValue([]) } }));

import { RestaurantDashboard } from '../features/dashboard/RestaurantDashboard';

let n = 0;
const order = (over: Partial<Order> = {}): Order => {
  n += 1;

  return {
    id: `o${n}`, orderNumber: `OP-${1000 + n}`, customerId: 'c', customerName: `Customer ${n}`, customerPhone: '', deliveryAddress: '', area: 'Latifabad',
    status: 'new', paymentStatus: 'pending', paymentMethod: 'cod', fulfillmentType: 'delivery', source: 'whatsapp', items: [],
    subtotal: 500, deliveryFee: 0, discount: 0, total: 500, createdAt: new Date().toISOString(), updatedAt: new Date().toISOString(), ...over,
  } as Order;
};

function mount() {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });

  return render(<QueryClientProvider client={client}><MemoryRouter><RestaurantDashboard /></MemoryRouter></QueryClientProvider>);
}

describe('Home action list (pure model)', () => {
  it('lists only real items: nothing waiting means nothing listed', () => {
    expect(buildHomeActions([], [], true)).toEqual([]);
    expect(buildHomeActions([order({ status: 'preparing' }), order({ status: 'completed' })], [], true)).toEqual([]);
  });

  it('counts new orders, payments to verify and chats waiting for a person, and a disconnected WhatsApp, each with a route', () => {
    const actions = buildHomeActions(
      [order(), order(), order({ paymentMethod: 'jazzcash', paymentStatus: 'verification_pending' }), order({ status: 'cancelled' })],
      [{ id: 'chat1', requiresHuman: true, customerName: 'Sara' }, { id: 'chat2', mode: 'ai' }],
      false,
    );

    expect(actions.map((a) => a.id)).toEqual(['whatsapp', 'payments', 'orders', 'chats']);
    expect(actions.find((a) => a.id === 'orders')?.label).toBe('2 new orders waiting');
    expect(actions.find((a) => a.id === 'payments')?.label).toBe('1 payment to verify');
    expect(actions.find((a) => a.id === 'chats')?.label).toBe('1 customer is waiting for a person');
    expect(actions.every((a) => a.to.startsWith('/') && a.cta.length > 0)).toBe(true);
  });
});

describe('Home comparison note', () => {
  it('says nothing unless the server sent a real, non-zero percentage', () => {
    expect(changeNote(null)).toBeNull();
    expect(changeNote(undefined)).toBeNull();
    expect(changeNote(0)).toBeNull();
    expect(changeNote(Number.NaN)).toBeNull();
    expect(changeNote(null, 'new_activity')).toBeNull();
    expect(changeNote(40, 'new_activity')).toBeNull();
  });

  it('names the baseline when there is one', () => {
    expect(changeNote(12)).toBe('12% more than yesterday');
    expect(changeNote(-8)).toBe('8% fewer than yesterday');
  });
});

describe('Home screen', () => {
  beforeEach(() => {
    n = 0;
    mocks.orders = [];
    mocks.chats = [];
    mocks.analytics = undefined;
    mocks.whatsappConnected = true;
    mocks.analyticsError = null;
  });
  afterEach(() => cleanup());

  it('greets plainly: the salutation, the name, no exclamation mark and no emoji', () => {
    mount();
    const heading = screen.getByRole('heading', { level: 1 });

    expect(heading.textContent).toBe('Assalam-o-Alaikum, Ayesha');
    expect(heading.textContent).not.toMatch(/!|\p{Extended_Pictographic}/u);
  });

  it('shows one calm line when nothing is waiting, and no action rows', () => {
    mount();

    expect(screen.getByTestId('home-actions-empty').textContent).toContain('Nothing is waiting for you');
    expect(document.querySelector('[data-testid^="home-action-"]:not([data-testid="home-actions"]):not([data-testid="home-actions-empty"])')).toBeNull();
  });

  it('lists what needs doing, each with its own button', () => {
    mocks.whatsappConnected = false;
    mocks.orders = [order(), order({ paymentMethod: 'jazzcash', paymentStatus: 'verification_pending' })];
    mount();

    const list = screen.getByTestId('home-actions');
    expect(within(list).getByTestId('home-action-whatsapp').textContent).toContain('WhatsApp is disconnected');
    expect(within(list).getByTestId('home-action-payments').textContent).toContain('1 payment to verify');
    expect(within(list).getByTestId('home-action-orders').textContent).toContain('1 new order waiting');
    expect(within(list).getByRole('button', { name: 'Reconnect' })).toBeTruthy();
    expect(within(list).getByRole('button', { name: 'Review payments' })).toBeTruthy();
    expect(within(list).getByRole('button', { name: 'Open orders' })).toBeTruthy();
    expect(within(list).queryByTestId('home-action-chats')).toBeNull();
  });

  it('shows a comparison only when it is real, and never a placeholder or a "new activity" pill', () => {
    mocks.analytics = {
      orders_today: { count: 6, change_pct: 12, state: 'up' },
      revenue_today: { amount: 4200, change_pct: 0, state: 'neutral' },
      customers_today: { count: 3, change_pct: null, state: 'new_activity' },
      pending_orders_count: 4,
    };
    mount();

    expect(screen.getByTestId('home-orders-note').textContent).toBe('12% more than yesterday');
    expect(screen.queryByTestId('home-sales-note')).toBeNull();
    expect(screen.queryByTestId('home-customers-note')).toBeNull();
    const text = document.body.textContent ?? '';
    expect(text).not.toContain('New activity');
    expect(text).not.toMatch(/vs yesterday/i);
    expect(screen.getByTestId('home-sales').textContent).toBe('PKR 4,200');
  });

  it('falls back to the in-progress count under Orders when there is no comparison', () => {
    mocks.analytics = { orders_today: { count: 6, change_pct: null }, revenue_today: { amount: 100 }, customers_today: { count: 1 }, pending_orders_count: 4 };
    mount();

    expect(screen.getByTestId('home-orders-note').textContent).toBe('4 in progress');
  });

  it('turns recent orders into a ruled list of buttons, not a table', () => {
    mocks.orders = [order({ total: 1550 }), order()];
    mount();
    const section = screen.getByTestId('home-recent-orders');

    expect(section.querySelector('table')).toBeNull();
    expect(within(section).getAllByRole('button', { name: /Open order OP-/ })).toHaveLength(2);
    expect(section.textContent).toContain('PKR 1,550');
  });
});
