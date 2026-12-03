// @vitest-environment jsdom
import { describe, it, expect, beforeEach, afterEach, vi } from 'vitest';
import { render, screen, fireEvent, act, cleanup, within } from '@testing-library/react';
import { MemoryRouter, useLocation } from 'react-router-dom';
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

import { OrderAlertCenter, ALERT_REPEAT_MS, ALERT_SILENCE_MS } from '../features/alerts/OrderAlertCenter';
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

function Where() {
  const location = useLocation();

  return <div data-testid="where">{location.pathname + location.search}</div>;
}

function mount() {
  return render(
    <MemoryRouter>
      <OrderAlertCenter />
      <Where />
    </MemoryRouter>
  );
}

let play: ReturnType<typeof vi.spyOn>;

beforeEach(() => {
  vi.useFakeTimers();
  state.orders = [];
  state.conversations = [];
  [confirmOrderAsync, cancelOrderAsync, verifyPaymentAsync, rejectPaymentAsync].forEach((fn) => fn.mockReset().mockResolvedValue({}));
  sessionStorage.clear();
  useUIStore.setState({ selectedOrderId: null, orderDetailOpen: false } as any);
  play = vi.spyOn(soundAlertService, 'playAlert').mockResolvedValue('played');
  vi.spyOn(soundAlertService, 'isEnabled').mockReturnValue(true);
});

afterEach(() => {
  cleanup();
  vi.useRealTimers();
  vi.restoreAllMocks();
});

const advance = async (ms: number) => {
  await act(async () => {
    await vi.advanceTimersByTimeAsync(ms);
  });
};

/** The strip shows one line until the owner opens it. */
const openList = () => {
  fireEvent.click(screen.getByTestId('order-alert-toggle'));
};

describe('OrderAlertCenter: a strip in the page and a repeating sound until the owner acts', () => {
  it('shows nothing and stays quiet when there is nothing to act on', async () => {
    mount();
    await advance(ALERT_REPEAT_MS * 2);

    expect(screen.queryByTestId('order-alert-center')).toBeNull();
    expect(play).not.toHaveBeenCalled();
  });

  it('a new order shows one line with the count first, then its details when opened, and rings at once', async () => {
    state.orders = [makeOrder()];
    mount();
    await advance(0);

    // Collapsed: one line, the count and the newest thing, and no buttons that could cover or be mistaken for the page's own.
    expect(screen.getByTestId('order-alert-summary').textContent).toContain('1 thing needs your action');
    expect(screen.getByTestId('order-alert-summary').textContent).toContain('New order #OP-0001');
    expect(screen.queryByRole('button', { name: /confirm/i })).toBeNull();
    expect(screen.getByTestId('order-alert-toggle').getAttribute('aria-expanded')).toBe('false');

    openList();
    expect(screen.getByTestId('order-alert-toggle').getAttribute('aria-expanded')).toBe('true');
    const popup = screen.getByTestId('order-alert-center');
    expect(popup.textContent).toContain('New order #OP-0001');
    expect(popup.textContent).toContain('Ali');
    expect(popup.textContent).toContain('Rs 1,100');
    expect(popup.textContent).toContain('2 x Zinger Burger');
    expect(screen.getByRole('button', { name: /confirm/i })).toBeTruthy();
    expect(screen.getByRole('button', { name: /reject/i })).toBeTruthy();
    expect(screen.getByRole('button', { name: /view/i })).toBeTruthy();
    expect(play).toHaveBeenCalledTimes(1);
    expect(play).toHaveBeenLastCalledWith('order', { speak: true });
  });

  it('is part of the page: it never floats over content, so it cannot hide a Save or Confirm button or swallow a tap', async () => {
    state.orders = [makeOrder(), makeOrder({ id: 'o2', orderNumber: '#OP-0002' })];
    mount();
    await advance(0);
    openList();

    const strip = screen.getByTestId('order-alert-center');
    for (const element of [strip, ...Array.from(strip.querySelectorAll('*'))]) {
      const classes = (element as HTMLElement).className?.toString() ?? '';
      expect(classes, `${element.tagName} must stay in the flow`).not.toMatch(/(^|\s)(fixed|absolute|sticky)(\s|$)/);
      expect(classes).not.toContain('z-[');
      expect(classes).not.toMatch(/(^|\s)pointer-events-none(\s|$)/);
    }
    expect(screen.getByTestId('order-alert-summary').textContent).toContain('2 things need your action');
  });

  it('every control on the strip is at least 44px tall on a phone', async () => {
    state.orders = [makeOrder()];
    mount();
    await advance(0);
    openList();

    const strip = screen.getByTestId('order-alert-center');
    for (const button of Array.from(strip.querySelectorAll('button'))) {
      expect(button.className, `"${button.textContent}" needs a 44px phone height`).toMatch(/(^|\s)h-11(\s|$)/);
    }
  });

  it('keeps ringing every 15 seconds while the order is untouched, and stops once it is handled', async () => {
    state.orders = [makeOrder()];
    const view = mount();
    await advance(0);
    expect(play).toHaveBeenCalledTimes(1);

    await advance(ALERT_REPEAT_MS);
    await advance(ALERT_REPEAT_MS);
    expect(play).toHaveBeenCalledTimes(3);
    expect(play).toHaveBeenLastCalledWith('order', { speak: false });

    state.orders = [makeOrder({ status: 'confirmed' })];
    view.rerender(
      <MemoryRouter>
        <OrderAlertCenter />
        <Where />
      </MemoryRouter>
    );
    await advance(ALERT_REPEAT_MS * 3);

    expect(screen.queryByTestId('order-alert-center')).toBeNull();
    expect(play).toHaveBeenCalledTimes(3);
  });

  it('an order that was already waiting when the page loaded still rings (no hidden baseline)', async () => {
    state.orders = [makeOrder({ id: 'old', orderNumber: '#OP-0099' })];
    mount();
    await advance(0);

    expect(screen.getByTestId('order-alert-center').textContent).toContain('#OP-0099');
    expect(play).toHaveBeenCalledTimes(1);
  });

  it('a second order rings again at once; the same order does not ring twice', async () => {
    state.orders = [makeOrder()];
    const view = mount();
    await advance(0);
    expect(play).toHaveBeenCalledTimes(1);

    state.orders = [makeOrder(), makeOrder({ id: 'o2', orderNumber: '#OP-0002' })];
    view.rerender(<MemoryRouter><OrderAlertCenter /><Where /></MemoryRouter>);
    await advance(0);
    expect(play).toHaveBeenCalledTimes(2);

    view.rerender(<MemoryRouter><OrderAlertCenter /><Where /></MemoryRouter>);
    await advance(0);
    expect(play).toHaveBeenCalledTimes(2);
  });

  it('Confirm confirms the order', async () => {
    state.orders = [makeOrder()];
    mount();
    await advance(0);
    openList();

    await act(async () => {
      fireEvent.click(screen.getByRole('button', { name: /confirm/i }));
    });

    expect(confirmOrderAsync).toHaveBeenCalledWith('o1');
  });

  it('Reject asks for a reason and then cancels the order with it', async () => {
    state.orders = [makeOrder()];
    mount();
    await advance(0);
    openList();

    fireEvent.click(screen.getByRole('button', { name: /reject/i }));
    expect(cancelOrderAsync).not.toHaveBeenCalled();
    await act(async () => {
      fireEvent.click(screen.getByRole('button', { name: 'Too busy right now' }));
    });

    expect(cancelOrderAsync).toHaveBeenCalledWith({ id: 'o1', reason: 'Too busy right now' });
  });

  it('View opens the order', async () => {
    state.orders = [makeOrder()];
    mount();
    await advance(0);
    openList();

    fireEvent.click(screen.getByRole('button', { name: /view/i }));

    expect(useUIStore.getState().selectedOrderId).toBe('o1');
    expect(useUIStore.getState().orderDetailOpen).toBe(true);
  });

  it('shows the error and keeps the order when an action fails', async () => {
    confirmOrderAsync.mockRejectedValue(new Error('Network down'));
    state.orders = [makeOrder()];
    mount();
    await advance(0);
    openList();

    await act(async () => {
      fireEvent.click(screen.getByRole('button', { name: /confirm/i }));
    });

    expect(screen.getByTestId('order-alert-center').textContent).toContain('Network down');
    expect(screen.getByTestId('alert-order:o1')).toBeTruthy();
  });

  it('a payment to verify gets its own sound and Verify / Reject', async () => {
    state.orders = [makeOrder({ paymentMethod: 'jazzcash', paymentStatus: 'verification_pending' })];
    mount();
    await advance(0);
    openList();

    expect(screen.getByTestId('order-alert-center').textContent).toContain('Verify payment #OP-0001');
    expect(play).toHaveBeenCalledWith('payment', { speak: true });
    await act(async () => {
      fireEvent.click(screen.getByRole('button', { name: /^verify$/i }));
    });
    expect(verifyPaymentAsync).toHaveBeenCalledWith('o1');
  });

  it('Silence mutes the sound for two minutes but the popup stays, then the sound returns', async () => {
    state.orders = [makeOrder()];
    mount();
    await advance(0);
    expect(play).toHaveBeenCalledTimes(1);

    fireEvent.click(screen.getByRole('button', { name: /silence/i }));
    await advance(ALERT_REPEAT_MS * 3);
    expect(play).toHaveBeenCalledTimes(1);
    expect(screen.getByTestId('order-alert-center')).toBeTruthy();

    await advance(ALERT_SILENCE_MS);
    await advance(ALERT_REPEAT_MS);
    expect(play.mock.calls.length).toBeGreaterThan(1);
  });

  it('asks for a tap when the browser blocks the sound, and unlocks it', async () => {
    play.mockResolvedValue('blocked');
    const unlock = vi.spyOn(soundAlertService, 'unlock').mockResolvedValue(true);
    state.orders = [makeOrder()];
    mount();
    await advance(0);

    const banner = screen.getByText(/browser is blocking the alert sound/i);
    await act(async () => {
      fireEvent.click(banner);
    });

    expect(unlock).toHaveBeenCalled();
  });

  it('a customer waiting for staff: Open chat goes to the conversation, Dismiss removes it for good', async () => {
    state.conversations = [{ id: 'c9', customerName: 'Sara', aiStatus: 'needs_attention' }, { id: 'c8', customerName: 'Omar', aiStatus: 'needs_attention' }];
    mount();
    await advance(0);
    openList();

    expect(screen.getByTestId('order-alert-center').textContent).toContain('Sara');
    expect(play).toHaveBeenCalledWith('chat', { speak: true });

    fireEvent.click(within(screen.getByTestId('alert-chat:c8')).getByRole('button', { name: /dismiss/i }));
    expect(screen.queryByTestId('alert-chat:c8')).toBeNull();
    expect(sessionStorage.getItem('orderpilot_dismissed_chat_alerts')).toContain('c8');

    fireEvent.click(within(screen.getByTestId('alert-chat:c9')).getByRole('button', { name: /open chat/i }));
    expect(screen.getByTestId('where').textContent).toBe('/inbox?conversation=c9');
  });

  it('does not alert about the chat the owner already has open in the inbox, only about the others', async () => {
    state.conversations = [{ id: 'c9', customerName: 'Sara', aiStatus: 'needs_attention' }, { id: 'c8', customerName: 'Omar', aiStatus: 'needs_attention' }];
    useUIStore.setState({ openInboxChatId: 'c9' } as any);
    mount();
    await advance(0);
    openList();

    expect(screen.queryByTestId('alert-chat:c9')).toBeNull();
    expect(screen.getByTestId('alert-chat:c8')).toBeTruthy();

    act(() => useUIStore.setState({ openInboxChatId: '' } as any));
    expect(screen.getByTestId('alert-chat:c9')).toBeTruthy();
  });

  it('a chat the team took over is no longer an alert, and the strip goes away', async () => {
    state.conversations = [{ id: 'c9', customerName: 'Sara', aiStatus: 'needs_attention', handlingMode: 'human' }];
    const view = mount();
    await advance(0);
    expect(screen.getByTestId('order-alert-center')).toBeTruthy();

    state.conversations = [{ id: 'c9', customerName: 'Sara', aiStatus: 'normal', handlingMode: 'human', isTakeoverActive: true, humanLastActivityAt: new Date().toISOString() }];
    view.rerender(
      <MemoryRouter>
        <OrderAlertCenter />
        <Where />
      </MemoryRouter>
    );
    await advance(0);

    expect(screen.queryByTestId('order-alert-center')).toBeNull();
  });

  it('reminds the team after 15 quiet minutes with its own wording and chime, and Open chat leaves the reminder until they reply', async () => {
    state.conversations = [{ id: 'c9', customerName: 'Sara', aiStatus: 'normal', handlingMode: 'human', isTakeoverActive: true, humanLastActivityAt: new Date(Date.now() - 14 * 60_000).toISOString() }];
    mount();
    await advance(0);
    expect(screen.queryByTestId('order-alert-center')).toBeNull();

    await advance(2 * 60_000);
    openList();
    const card = screen.getByTestId('alert-chat-idle:c9');
    expect(card.textContent).toContain('This chat is still with you');
    expect(card.textContent).toContain('Sara');
    expect(card.textContent).toContain('30 minutes');
    expect(play).toHaveBeenCalledWith('chat', { speak: true });

    fireEvent.click(within(card).getByRole('button', { name: /open chat/i }));
    expect(screen.getByTestId('where').textContent).toBe('/inbox?conversation=c9');
    expect(screen.getByTestId('alert-chat-idle:c9')).toBeTruthy();
  });

  it('shows three alerts and the rest behind "Show more"', async () => {
    state.orders = [1, 2, 3, 4, 5].map((n) => makeOrder({ id: `o${n}`, orderNumber: `#OP-000${n}` }));
    mount();
    await advance(0);
    openList();

    expect(screen.getAllByRole('listitem')).toHaveLength(3);
    fireEvent.click(screen.getByRole('button', { name: /show 2 more/i }));
    expect(screen.getAllByRole('listitem')).toHaveLength(5);
  });

  it('shows the strip but plays nothing when sound alerts are switched off in Settings', async () => {
    vi.spyOn(soundAlertService, 'isEnabled').mockReturnValue(false);
    play.mockResolvedValue('disabled');
    state.orders = [makeOrder()];
    mount();
    await advance(ALERT_REPEAT_MS);

    expect(screen.getByTestId('order-alert-center')).toBeTruthy();
    expect(screen.queryByRole('button', { name: /silence/i })).toBeNull();
  });
});

