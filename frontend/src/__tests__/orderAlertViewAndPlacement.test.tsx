// @vitest-environment jsdom
import { describe, it, expect, beforeEach, afterEach, vi } from 'vitest';
import { render, screen, fireEvent, act, cleanup, within } from '@testing-library/react';
import { MemoryRouter } from 'react-router-dom';
import type { Order } from '../types';

const state: { orders: Order[]; conversations: any[] } = { orders: [], conversations: [] };
const confirmOrderAsync = vi.fn();
const cancelOrderAsync = vi.fn();
const verifyPaymentAsync = vi.fn();
const rejectPaymentAsync = vi.fn();

vi.mock('../hooks/useOrders', () => ({
  useOrders: () => ({ orders: state.orders, confirmOrderAsync, cancelOrderAsync, verifyPaymentAsync, rejectPaymentAsync }),
}));
vi.mock('../hooks/useInbox', () => ({
  useInbox: () => ({ conversations: state.conversations }),
}));

import { OrderAlertCenter, ALERT_REPEAT_MS } from '../features/alerts/OrderAlertCenter';
import { soundAlertService } from '../services/soundAlert.service';
import { useUIStore } from '../store/ui.store';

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

const receipt = (overrides: Partial<Order> = {}) => makeOrder({ paymentMethod: 'jazzcash', paymentStatus: 'verification_pending', ...overrides });

function tree() {
  return (
    <MemoryRouter>
      <OrderAlertCenter />
    </MemoryRouter>
  );
}

let play: ReturnType<typeof vi.spyOn>;
const openList = () => {
  fireEvent.click(screen.getByTestId('order-alert-toggle'));
};
const advance = async (ms: number) => {
  await act(async () => {
    await vi.advanceTimersByTimeAsync(ms);
  });
};

beforeEach(() => {
  vi.useFakeTimers();
  state.orders = [];
  state.conversations = [];
  [confirmOrderAsync, cancelOrderAsync, verifyPaymentAsync, rejectPaymentAsync].forEach((fn) => fn.mockReset().mockResolvedValue({}));
  sessionStorage.clear();
  localStorage.clear();
  Object.defineProperty(window, 'innerWidth', { value: 1024, configurable: true, writable: true });
  Object.defineProperty(window, 'innerHeight', { value: 768, configurable: true, writable: true });
  useUIStore.setState({ selectedOrderId: null, orderDetailOpen: false } as any);
  play = vi.spyOn(soundAlertService, 'playAlert').mockResolvedValue('played');
  vi.spyOn(soundAlertService, 'isEnabled').mockReturnValue(true);
});

afterEach(() => {
  cleanup();
  vi.useRealTimers();
  vi.restoreAllMocks();
});

describe('Viewing an alert answers it', () => {
  it('View opens the order and the alert goes away, and so does its sound', async () => {
    state.orders = [receipt()];
    render(tree());
    await advance(0);
    expect(play).toHaveBeenCalledTimes(1);
    openList();

    fireEvent.click(screen.getByRole('button', { name: /^view$/i }));
    await advance(0);

    expect(useUIStore.getState().selectedOrderId).toBe('o1');
    expect(useUIStore.getState().orderDetailOpen).toBe(true);
    expect(screen.queryByTestId('order-alert-center')).toBeNull();

    await advance(ALERT_REPEAT_MS * 4);
    expect(play).toHaveBeenCalledTimes(1);
  });

  it('only the viewed alert goes: the others stay and keep ringing', async () => {
    state.orders = [receipt({ id: 'p1', orderNumber: '#OP-0001' }), makeOrder({ id: 'n2', orderNumber: '#OP-0002' })];
    render(tree());
    await advance(0);
    openList();

    fireEvent.click(within(screen.getByTestId('alert-payment:p1')).getByRole('button', { name: /^view$/i }));
    await advance(0);

    expect(screen.queryByTestId('alert-payment:p1')).toBeNull();
    expect(screen.getByTestId('alert-order:n2')).toBeTruthy();
    const before = play.mock.calls.length;
    await advance(ALERT_REPEAT_MS);
    expect(play.mock.calls.length).toBeGreaterThan(before);
  });

  it('a viewed alert stays hidden after a refresh of the page (same tab)', async () => {
    state.orders = [receipt()];
    const first = render(tree());
    await advance(0);
    openList();
    fireEvent.click(screen.getByRole('button', { name: /^view$/i }));
    await advance(0);
    first.unmount();

    render(tree());
    await advance(0);

    expect(screen.queryByTestId('order-alert-center')).toBeNull();
  });

  it('an order that moves on alerts again: a viewed new order becomes a payment to verify', async () => {
    state.orders = [makeOrder({ paymentMethod: 'jazzcash', paymentStatus: 'pending' })];
    const view = render(tree());
    await advance(0);
    openList();
    fireEvent.click(screen.getByRole('button', { name: /^view$/i }));
    await advance(0);
    expect(screen.queryByTestId('order-alert-center')).toBeNull();
    play.mockClear();

    state.orders = [receipt()];
    view.rerender(tree());
    await advance(0);

    expect(screen.getByTestId('alert-payment:o1')).toBeTruthy();
    expect(play).toHaveBeenCalledWith('payment', { speak: true });
  });

  it('a viewed order that was then handled is forgotten, so a new order alerts normally', async () => {
    state.orders = [makeOrder()];
    const view = render(tree());
    await advance(0);
    openList();
    fireEvent.click(screen.getByRole('button', { name: /^view$/i }));
    await advance(0);

    state.orders = [makeOrder({ status: 'confirmed' })];
    view.rerender(tree());
    await advance(0);
    expect(sessionStorage.getItem('orderpilot_viewed_order_alerts')).toBe('[]');

    state.orders = [makeOrder({ id: 'o9', orderNumber: '#OP-0009' })];
    view.rerender(tree());
    await advance(0);
    // The strip was already open when the viewed order was handled, and it stays open.
    expect(screen.getByTestId('alert-order:o9')).toBeTruthy();
  });

  it('opening a customer chat also takes it off the list', async () => {
    state.conversations = [{ id: 'c9', customerName: 'Sara', aiStatus: 'needs_attention' }];
    render(tree());
    await advance(0);
    openList();

    fireEvent.click(screen.getByRole('button', { name: /open chat/i }));
    await advance(0);

    expect(screen.queryByTestId('order-alert-center')).toBeNull();
  });
});

describe('The alert strip does not float, so there is nothing to drag', () => {
  it('has no drag handle and no inline position, and a position saved by the old floating popup is ignored', async () => {
    localStorage.setItem('orderpilot_alert_position', JSON.stringify({ right: 40, bottom: 40 }));
    state.orders = [receipt()];
    render(tree());
    await advance(0);

    expect(screen.queryByTestId('order-alert-handle')).toBeNull();
    const strip = screen.getByTestId('order-alert-center');
    expect(strip.getAttribute('style')).toBeNull();
    expect(strip.className).not.toContain('fixed');
  });

  it('is the same on a phone and on a desktop: a strip in the page flow', async () => {
    for (const width of [390, 1280]) {
      Object.defineProperty(window, 'innerWidth', { value: width, configurable: true, writable: true });
      state.orders = [receipt()];
      const view = render(tree());
      await advance(0);
      const strip = screen.getByTestId('order-alert-center');
      expect(strip.className).toContain('mb-4');
      expect(strip.className).not.toMatch(/(^|\s)(fixed|absolute|sticky)(\s|$)/);
      view.unmount();
    }
  });
});
