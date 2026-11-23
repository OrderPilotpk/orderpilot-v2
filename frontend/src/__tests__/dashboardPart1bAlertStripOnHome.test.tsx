// @vitest-environment jsdom
import { describe, it, expect, beforeEach, afterEach, vi } from 'vitest';
import { render, screen, act, cleanup } from '@testing-library/react';
import { MemoryRouter } from 'react-router-dom';
import type { Order } from '../types';

const state: { orders: Order[]; conversations: any[] } = { orders: [], conversations: [] };

vi.mock('../hooks/useOrders', () => ({
  useOrders: () => ({ orders: state.orders, confirmOrderAsync: vi.fn(), cancelOrderAsync: vi.fn(), verifyPaymentAsync: vi.fn(), rejectPaymentAsync: vi.fn() }),
}));
vi.mock('../hooks/useInbox', () => ({
  useInbox: () => ({ conversations: state.conversations }),
}));

import { OrderAlertCenter, ALERT_REPEAT_MS } from '../features/alerts/OrderAlertCenter';
import { soundAlertService } from '../services/soundAlert.service';
import { useWorkspaceStore } from '../store/workspace.store';

function makeOrder(overrides: Partial<Order> = {}): Order {
  return {
    id: 'o1', orderNumber: '#OP-0001', customerId: 'c1', customerName: 'Ali', customerPhone: '+923001234567',
    deliveryAddress: 'Unit 7', area: 'Latifabad', status: 'new',
    items: [{ id: 'i1', menuItemId: 'm1', name: 'Zinger Burger', price: 550, quantity: 2 }],
    subtotal: 1100, deliveryFee: 0, discount: 0, total: 1100, paymentMethod: 'cod', paymentStatus: 'pending',
    createdAt: new Date().toISOString(), updatedAt: new Date().toISOString(), source: 'whatsapp', fulfillmentType: 'delivery',
    ...overrides,
  } as Order;
}

function mountAt(path: string) {
  return render(
    <MemoryRouter initialEntries={[path]}>
      <OrderAlertCenter />
    </MemoryRouter>
  );
}

let play: ReturnType<typeof vi.spyOn>;
const originalWorkspace = useWorkspaceStore.getState().currentWorkspace;

beforeEach(() => {
  vi.useFakeTimers();
  state.orders = [makeOrder()];
  state.conversations = [];
  sessionStorage.clear();
  useWorkspaceStore.setState({ currentWorkspace: { ...originalWorkspace, vertical: 'restaurant' } as any });
  play = vi.spyOn(soundAlertService, 'playAlert').mockResolvedValue('played');
  vi.spyOn(soundAlertService, 'isEnabled').mockReturnValue(true);
});

afterEach(() => {
  cleanup();
  vi.useRealTimers();
  vi.restoreAllMocks();
  useWorkspaceStore.setState({ currentWorkspace: originalWorkspace });
});

describe('the alert strip on the restaurant Home page', () => {
  it('shows only its one-line count there, without a second list of the items Home already lists', () => {
    mountAt('/dashboard');
    expect(screen.getByTestId('order-alert-summary').textContent).toContain('1 thing needs your action');
    expect(screen.getByTestId('order-alert-summary').textContent).toContain('listed below');
    expect(screen.queryByTestId('order-alert-toggle')).toBeNull();
    expect(document.getElementById('order-alert-list')).toBeNull();
  });

  it('keeps the sound and the silence control on Home', async () => {
    mountAt('/dashboard');
    await act(async () => {});
    expect(play).toHaveBeenCalled();
    expect(screen.getByRole('button', { name: /Silence the alert sound/ })).toBeTruthy();
    const before = play.mock.calls.length;
    await act(async () => { vi.advanceTimersByTime(ALERT_REPEAT_MS + 10); });
    expect(play.mock.calls.length).toBeGreaterThan(before);
  });

  it('still offers the full Review list on every other page', () => {
    mountAt('/orders');
    expect(screen.getByTestId('order-alert-toggle')).toBeTruthy();
    expect(screen.getByTestId('order-alert-summary').textContent).not.toContain('listed below');
  });

  it('keeps the Review list on the dashboard of a business that is not a restaurant (it has no Home action list)', () => {
    useWorkspaceStore.setState({ currentWorkspace: { ...originalWorkspace, vertical: 'salon' } as any });
    mountAt('/dashboard');
    expect(screen.getByTestId('order-alert-toggle')).toBeTruthy();
  });
});
