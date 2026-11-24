// @vitest-environment jsdom
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';
import { MemoryRouter } from 'react-router-dom';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';

const mocks = vi.hoisted(() => ({
  role: 'owner',
  orders: [] as unknown[],
  whatsappConnected: false,
  menuItems: [] as unknown[],
  tables: [] as unknown[],
  domain: { canonical_url: 'https://burger.orderpilot.pk', default_url: 'https://burger.orderpilot.pk' } as unknown,
}));

vi.mock('../store/workspace.store', () => ({
  useWorkspaceStore: () => ({
    currentUser: { role: mocks.role, name: 'Ayesha Khan' },
    currentWorkspace: { id: 'w1', name: 'Burger Barn', whatsappConnected: mocks.whatsappConnected, dineInEnabled: true },
  }),
}));
vi.mock('../store/ui.store', () => ({ useUIStore: (selector: (s: unknown) => unknown) => selector({ openOrderDetail: vi.fn() }) }));
vi.mock('../hooks/useOrders', () => ({ useOrders: () => ({ orders: mocks.orders, isLoading: false, error: null }) }));
vi.mock('../hooks/useInbox', () => ({ useInbox: () => ({ conversations: [] }) }));
vi.mock('../hooks/useAnalytics', () => ({ useAnalytics: () => ({ data: undefined, isLoading: false, error: null, refetch: vi.fn() }) }));
vi.mock('../api/orders.api', () => ({ ordersApi: { getActiveOrdersCount: vi.fn().mockResolvedValue(0) } }));
vi.mock('../api/conversations.api', () => ({ conversationsApi: { getConversations: vi.fn().mockResolvedValue([]) } }));
vi.mock('../api/catalog.api', () => ({ catalogApi: { getMenuItems: vi.fn(async () => mocks.menuItems) } }));
vi.mock('../api/workspace.api', () => ({
  workspaceApi: {
    getTableOrderingSettings: vi.fn(async () => ({ tables: mocks.tables })),
    getStorefrontDomain: vi.fn(async () => mocks.domain),
  },
}));
vi.mock('sonner', () => ({ toast: { success: vi.fn(), error: vi.fn() } }));

import { RestaurantDashboard } from '../features/dashboard/RestaurantDashboard';

function mount() {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });

  return render(<QueryClientProvider client={client}><MemoryRouter><RestaurantDashboard /></MemoryRouter></QueryClientProvider>);
}

describe('Home: get-live checklist', () => {
  beforeEach(() => {
    window.localStorage.clear();
    mocks.role = 'owner';
    mocks.orders = [];
    mocks.whatsappConnected = false;
    mocks.menuItems = [];
    mocks.tables = [];
    mocks.domain = { canonical_url: 'https://burger.orderpilot.pk', default_url: 'https://burger.orderpilot.pk' };
  });
  afterEach(() => cleanup());

  it('shows how far set up is and the one next step for a brand new restaurant', async () => {
    mount();
    const card = await screen.findByTestId('go-live');
    expect(screen.getByTestId('go-live-count').textContent).toBe('0 of 4 done');
    expect(screen.getByTestId('go-live-next').textContent).toContain('Next: Add your menu');
    expect(card.querySelector('[role="progressbar"]')?.getAttribute('aria-valuenow')).toBe('0');
    expect(screen.getByRole('link', { name: 'Add dishes' }).getAttribute('href')).toBe('/menu');
  });

  it('moves on as steps are done', async () => {
    mocks.menuItems = [{ id: 'm1' }];
    mocks.whatsappConnected = true;
    mount();
    await screen.findByTestId('go-live');
    await waitFor(() => expect(screen.getByTestId('go-live-count').textContent).toBe('2 of 4 done'));
    expect(screen.getByTestId('go-live-next').textContent).toContain('Next: Get your first order');
    expect(screen.getByTestId('go-live-step-menu').getAttribute('data-done')).toBe('true');
  });

  it('disappears once everything is done', async () => {
    mocks.menuItems = [{ id: 'm1' }];
    mocks.whatsappConnected = true;
    mocks.orders = [{ id: 'o1', orderNumber: 'OP-1', customerName: 'A', status: 'new', paymentStatus: 'pending', paymentMethod: 'cod', fulfillmentType: 'delivery', total: 100, createdAt: new Date().toISOString() }];
    mocks.tables = [{ number: '1' }];
    mount();
    await screen.findByTestId('home');
    // Give the menu and table queries time to answer, so "nothing shown" is the real result and not just "not loaded yet".
    await new Promise((r) => setTimeout(r, 60));
    expect(screen.queryByTestId('go-live')).toBeNull();
  });

  it('can be hidden, and stays hidden for that restaurant', async () => {
    const first = mount();
    fireEvent.click(await screen.findByRole('button', { name: 'Hide this checklist' }));
    expect(screen.queryByTestId('go-live')).toBeNull();
    first.unmount();
    mount();
    await screen.findByTestId('home');
    expect(screen.queryByTestId('go-live')).toBeNull();
  });

  it('is not shown to staff who do not set the restaurant up', async () => {
    mocks.role = 'operator';
    mount();
    await screen.findByTestId('home');
    expect(screen.queryByTestId('go-live')).toBeNull();
    expect(screen.queryByTestId('store-link')).toBeNull();
  });
});

describe('Home: store link', () => {
  beforeEach(() => {
    window.localStorage.clear();
    mocks.role = 'owner';
    mocks.orders = [];
    mocks.menuItems = [{ id: 'm' }];
    mocks.tables = [];
    mocks.domain = { canonical_url: 'https://burger.orderpilot.pk', default_url: 'https://burger.orderpilot.pk' };
  });
  afterEach(() => cleanup());

  it('shows the address from the server with copy, WhatsApp and open actions', async () => {
    mount();
    expect((await screen.findByTestId('store-link-url')).textContent).toBe('https://burger.orderpilot.pk');
    const wa = screen.getByTestId('store-link-whatsapp') as HTMLAnchorElement;
    expect(wa.href.startsWith('https://wa.me/?text=')).toBe(true);
    expect(decodeURIComponent(wa.href.split('text=')[1])).toBe('Order from Burger Barn here: https://burger.orderpilot.pk');
    expect(wa.rel).toContain('noopener');
    expect(screen.getByRole('button', { name: /copy link/i })).toBeTruthy();
  });

  it('shows nothing when the server has no usable address', async () => {
    mocks.domain = { canonical_url: null, default_url: null };
    mount();
    await screen.findByTestId('home');
    await new Promise((r) => setTimeout(r, 30));
    expect(screen.queryByTestId('store-link')).toBeNull();
  });
});
