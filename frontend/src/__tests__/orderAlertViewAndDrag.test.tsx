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
    fireEvent.click(screen.getByRole('button', { name: /^view$/i }));
    await advance(0);

    state.orders = [makeOrder({ status: 'confirmed' })];
    view.rerender(tree());
    await advance(0);
    expect(sessionStorage.getItem('orderpilot_viewed_order_alerts')).toBe('[]');

    state.orders = [makeOrder({ id: 'o9', orderNumber: '#OP-0009' })];
    view.rerender(tree());
    await advance(0);
    expect(screen.getByTestId('alert-order:o9')).toBeTruthy();
  });

  it('opening a customer chat also takes it off the list', async () => {
    state.conversations = [{ id: 'c9', customerName: 'Sara', aiStatus: 'needs_attention' }];
    render(tree());
    await advance(0);

    fireEvent.click(screen.getByRole('button', { name: /open chat/i }));
    await advance(0);

    expect(screen.queryByTestId('order-alert-center')).toBeNull();
  });
});

describe('The alert popup can be moved', () => {
  const rect = { left: 600, right: 1000, top: 300, bottom: 740, width: 400, height: 440, x: 600, y: 300, toJSON: () => ({}) };

  const handle = () => screen.getByTestId('order-alert-handle');
  const pointer = (type: string, x: number, y: number, target: Element = handle()) =>
    fireEvent(target, new MouseEvent(type, { clientX: x, clientY: y, button: 0, bubbles: true }));
  const popup = () => screen.getByTestId('order-alert-center');

  beforeEach(() => {
    vi.spyOn(HTMLElement.prototype, 'getBoundingClientRect').mockReturnValue(rect as DOMRect);
    state.orders = [receipt()];
  });

  it('starts in the bottom right corner with no custom position', async () => {
    render(tree());
    await advance(0);

    expect(popup().style.right).toBe('');
    expect(popup().style.bottom).toBe('');
  });

  it('follows the pointer when the header is dragged and remembers where it was left', async () => {
    render(tree());
    await advance(0);

    pointer('pointerdown', 800, 320);
    pointer('pointermove', 700, 270); // 100 px left, 50 px up
    expect(popup().style.right).toBe('124px'); // was 24 from the right edge
    expect(popup().style.bottom).toBe('78px'); // was 28 from the bottom edge
    pointer('pointerup', 700, 270);

    expect(JSON.parse(localStorage.getItem('orderpilot_alert_position') || 'null')).toEqual({ right: 124, bottom: 78 });
  });

  it('never leaves the screen', async () => {
    render(tree());
    await advance(0);

    pointer('pointerdown', 800, 320);
    pointer('pointermove', -5000, -5000);
    expect(popup().style.right).toBe('624px'); // 1024 wide minus the 400 px card
    expect(popup().style.bottom).toBe('328px'); // 768 high minus the 440 px card
    pointer('pointermove', 9000, 9000);
    expect(popup().style.right).toBe('0px');
    expect(popup().style.bottom).toBe('0px');
  });

  it('comes back on the next visit where the owner left it', async () => {
    localStorage.setItem('orderpilot_alert_position', JSON.stringify({ right: 200, bottom: 120 }));

    render(tree());
    await advance(0);

    expect(popup().style.right).toBe('200px');
    expect(popup().style.bottom).toBe('120px');
  });

  it('a double-click on the header puts it back in the corner', async () => {
    localStorage.setItem('orderpilot_alert_position', JSON.stringify({ right: 200, bottom: 120 }));
    render(tree());
    await advance(0);

    fireEvent.doubleClick(handle());

    expect(popup().style.right).toBe('');
    expect(localStorage.getItem('orderpilot_alert_position')).toBeNull();
  });

  it('pressing the Silence button does not start a drag', async () => {
    render(tree());
    await advance(0);

    const silence = screen.getByRole('button', { name: /silence/i });
    pointer('pointerdown', 900, 320, silence);
    pointer('pointermove', 600, 100);

    expect(popup().style.right).toBe('');
  });

  it('on a phone the popup is a fixed bottom sheet: no dragging, and a saved position is ignored', async () => {
    Object.defineProperty(window, 'innerWidth', { value: 400, configurable: true, writable: true });
    localStorage.setItem('orderpilot_alert_position', JSON.stringify({ right: 200, bottom: 120 }));
    render(tree());
    await advance(0);

    expect(popup().style.right).toBe('');
    pointer('pointerdown', 200, 320);
    pointer('pointermove', 100, 200);
    expect(popup().style.right).toBe('');
  });

  it('a saved position is pulled back on screen when the window gets smaller', async () => {
    localStorage.setItem('orderpilot_alert_position', JSON.stringify({ right: 600, bottom: 100 }));
    render(tree());
    await advance(0);

    Object.defineProperty(window, 'innerWidth', { value: 800, configurable: true, writable: true });
    await act(async () => {
      window.dispatchEvent(new Event('resize'));
    });

    expect(popup().style.right).toBe('400px'); // 800 wide minus the 400 px card
  });

  it('ignores a broken saved position', async () => {
    localStorage.setItem('orderpilot_alert_position', 'not json');
    render(tree());
    await advance(0);

    expect(popup().style.right).toBe('');
  });
});
