// @vitest-environment jsdom
import React from 'react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { cleanup, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import type { Order } from '../types';

const mocks = vi.hoisted(() => ({
  confirmOrderAsync: vi.fn(),
  startPreparingAsync: vi.fn(),
  markReadyAsync: vi.fn(),
  completeOrderAsync: vi.fn(),
  cancelOrderAsync: vi.fn(),
  unconfirmOrderAsync: vi.fn(),
  verifyPaymentAsync: vi.fn(),
  rejectPaymentAsync: vi.fn(),
  openOrderDetail: vi.fn(),
  toastError: vi.fn(),
  toastSuccess: vi.fn(),
}));

vi.mock('sonner', () => ({ toast: { error: mocks.toastError, success: mocks.toastSuccess } }));
vi.mock('../hooks/useOrders', () => ({ useOrders: () => ({ ...mocks, orders: [] }) }));
vi.mock('../store/ui.store', () => ({ useUIStore: () => ({ openOrderDetail: mocks.openOrderDetail }) }));
vi.mock('../store/dateFilter.store', () => ({ useDateFilterStore: () => ({ isDateInFilter: () => true }) }));
vi.mock('../store/workspace.store', () => ({ useWorkspaceStore: (selector: (s: any) => unknown) => selector({ currentUser: { role: 'owner' } }) }));

import { OrdersKanban } from '../features/orders/OrdersKanban';
import { OrderBoardCard, compactAge } from '../features/orders/OrderBoardCard';

let sequence = 0;
function makeOrder(overrides: Partial<Order> = {}): Order {
  sequence += 1;
  return {
    id: `o${sequence}`, orderNumber: `OP-${1000 + sequence}`, customerId: 'c1', customerName: `Customer ${sequence}`, customerPhone: '+923001234567',
    deliveryAddress: 'House 34, Qasimabad', area: 'Qasimabad', status: 'new', paymentStatus: 'pending', paymentMethod: 'cod', fulfillmentType: 'delivery', source: 'whatsapp',
    items: [{ id: 'i1', menuItemId: 'm1', name: 'Zinger Burger', price: 550, quantity: 2 }, { id: 'i2', menuItemId: 'm2', name: 'Fries', price: 150, quantity: 1 }],
    subtotal: 1250, deliveryFee: 0, discount: 0, total: 1250,
    createdAt: new Date().toISOString(), updatedAt: new Date().toISOString(),
    ...overrides,
  } as Order;
}

const desktop = (container: HTMLElement) => container.querySelector('.hidden.md\\:block') as HTMLElement;
const lane = (container: HTMLElement, title: string) => within(desktop(container)).getByRole('heading', { name: title }).closest('div[class*="min-w-[230px]"]') as HTMLElement;

function renderBoard(orders: Order[]) {
  return render(<OrdersKanban ordersOverride={orders} />);
}

describe('Orders board: compact cards, payment lanes and arrow buttons', () => {
  beforeEach(() => {
    sequence = 0;
    Object.values(mocks).forEach((fn) => fn.mockReset());
    [mocks.confirmOrderAsync, mocks.startPreparingAsync, mocks.markReadyAsync, mocks.completeOrderAsync, mocks.cancelOrderAsync, mocks.verifyPaymentAsync, mocks.rejectPaymentAsync]
      .forEach((fn) => fn.mockResolvedValue({}));
  });
  afterEach(() => cleanup());

  describe('compact card', () => {
    it('shows only the essentials until the card is opened', () => {
      const order = makeOrder();
      const { container } = renderBoard([order]);
      const card = within(desktop(container)).getByTestId(`order-card-${order.id}`);

      expect(card.textContent).toContain(order.orderNumber);
      expect(card.textContent).toContain(order.customerName);
      const lines = within(card).getByTestId(`order-card-lines-${order.id}`);
      expect(lines.textContent).toMatch(/2×\s*Zinger Burger/);
      expect(lines.textContent).toMatch(/1×\s*Fries/);
      expect(card.textContent).toContain('COD');
      expect(card.textContent).toContain('1,250');
      // exactly one forward action on the slip
      expect(within(card).getAllByRole('button', { name: 'Confirm' })).toHaveLength(1);
      expect(within(desktop(container)).queryByTestId(`order-card-details-${order.id}`)).toBeNull();
      expect(card.textContent).not.toContain('House 34');
    });

    it('a live card has no details arrow (clicking the card opens the order): one forward button and one X, and the source beside the name', () => {
      const order = makeOrder({ source: 'manual' });
      const { container } = renderBoard([order]);
      const card = within(desktop(container)).getByTestId(`order-card-${order.id}`);

      expect(within(card).queryByRole('button', { name: 'Show order details' })).toBeNull();
      expect(within(card).getAllByRole('button', { name: 'Cancel order' })).toHaveLength(1);
      expect(within(card).getAllByRole('button', { name: 'Confirm' })).toHaveLength(1);
      expect(within(card).getByTestId('order-card-source').textContent).toBe('Manual');
      expect(card.textContent).toContain('Zinger Burger');
      expect(card.textContent).toContain('Fries');
    });

    it('a finished order keeps the small arrow that opens and closes its details in place', () => {
      const order = makeOrder({ status: 'completed' });
      const Harness = () => {
        const [open, setOpen] = React.useState(false);
        return <OrderBoardCard order={order} expanded={open} onToggleExpand={() => setOpen((v) => !v)} />;
      };
      render(<Harness />);

      expect(screen.queryByTestId(`order-card-details-${order.id}`)).toBeNull();
      fireEvent.click(screen.getByRole('button', { name: 'Show order details' }));
      const details = screen.getByTestId(`order-card-details-${order.id}`);
      expect(details.textContent).toMatch(/2×\s*Zinger Burger/);
      expect(details.textContent).toContain('House 34, Qasimabad');
      fireEvent.click(screen.getByRole('button', { name: 'Hide order details' }));
      expect(screen.queryByTestId(`order-card-details-${order.id}`)).toBeNull();
    });

    it('clicking the card opens the full order, clicking a button does not', () => {
      const order = makeOrder({ status: 'confirmed' });
      const { container } = renderBoard([order]);
      const card = within(desktop(container)).getByTestId(`order-card-${order.id}`);

      fireEvent.click(within(card).getByRole('button', { name: 'Start preparing' }));
      expect(mocks.openOrderDetail).not.toHaveBeenCalled();

      fireEvent.click(card);
      expect(mocks.openOrderDetail).toHaveBeenCalledWith(order.id);
    });

    it('lets a long payment label wrap and keeps the full text in a tooltip instead of cutting it off', () => {
      const order = makeOrder({ status: 'confirmed', source: 'web', paymentMethod: 'jazzcash', paymentStatus: 'verification_pending', hasPaymentReceipt: true });
      const { container } = renderBoard([order]);
      const label = within(within(desktop(container)).getByTestId(`order-card-${order.id}`)).getAllByText('Screenshot received: verify')[0];
      expect(label.className).not.toContain('truncate');
      expect(label.parentElement?.getAttribute('title')).toBe('Screenshot received: verify');
    });

    it('writes the age of an order in the short form of the design', () => {
      const now = Date.parse('2026-12-10T12:00:00Z');
      expect(compactAge('2026-12-10T11:59:40Z', now)).toBe('now');
      expect(compactAge('2026-12-10T11:58:00Z', now)).toBe('2m ago');
      expect(compactAge('2026-12-10T08:30:00Z', now)).toBe('3h ago');
      expect(compactAge('2026-12-06T12:00:00Z', now)).toBe('4d ago');
      expect(compactAge(undefined, now)).toBe('');
      expect(compactAge('not a date', now)).toBe('');
    });

    it('shows one payment badge for each payment state', () => {
      const cases: Array<[Partial<Order>, string]> = [
        [{ paymentMethod: 'jazzcash', paymentStatus: 'paid' }, 'Paid · JazzCash'],
        [{ paymentMethod: 'cod', paymentStatus: 'paid' }, 'Paid'],
        [{ fulfillmentType: 'dine_in', tableNumber: '4', paymentMethod: 'cash', paymentStatus: 'pending' }, 'Pay at table'],
        [{ fulfillmentType: 'pickup', paymentMethod: 'cod', paymentStatus: 'pending' }, 'Pay at pickup'],
      ];
      for (const [overrides, text] of cases) {
        const order = makeOrder({ status: 'confirmed', ...overrides });
        const { container, unmount } = renderBoard([order]);
        expect(within(desktop(container)).getByTestId(`order-card-${order.id}`).textContent).toContain(text);
        unmount();
      }
    });
  });

  describe('payment lanes on the board', () => {
    it('shows Awaiting receipt and Payment verification as lanes in front of the kitchen stages, with their orders', () => {
      const receipt = makeOrder({ paymentMethod: 'jazzcash', paymentStatus: 'awaiting_receipt' });
      const verify = makeOrder({ paymentMethod: 'jazzcash', paymentStatus: 'verification_pending', hasPaymentReceipt: true });
      const normal = makeOrder();
      const { container } = renderBoard([receipt, verify, normal]);
      const titles = Array.from(desktop(container).querySelectorAll('h3')).map((el) => el.textContent);

      expect(titles.slice(0, 3)).toEqual(['Awaiting receipt', 'Payment verification', 'New']);
      expect(within(lane(container, 'Awaiting receipt')).getByTestId(`order-card-${receipt.id}`)).toBeTruthy();
      expect(within(lane(container, 'Payment verification')).getByTestId(`order-card-${verify.id}`)).toBeTruthy();
      expect(within(lane(container, 'New')).getByTestId(`order-card-${normal.id}`)).toBeTruthy();
      expect(within(lane(container, 'New')).queryByTestId(`order-card-${receipt.id}`)).toBeNull();
    });

    it('has no payment lanes while no order waits for a payment decision', () => {
      const { container } = renderBoard([makeOrder(), makeOrder({ status: 'preparing' })]);

      expect(within(desktop(container)).queryByRole('heading', { name: 'Awaiting receipt' })).toBeNull();
      expect(within(desktop(container)).queryByRole('heading', { name: 'Payment verification' })).toBeNull();
    });

    it('does not show cancelled or completed orders in a payment lane', () => {
      const { container } = renderBoard([
        makeOrder({ status: 'cancelled', paymentMethod: 'jazzcash', paymentStatus: 'awaiting_receipt' }),
        makeOrder({ status: 'completed', paymentMethod: 'jazzcash', paymentStatus: 'verification_pending' }),
      ]);

      expect(within(desktop(container)).queryByRole('heading', { name: 'Awaiting receipt' })).toBeNull();
      expect(within(desktop(container)).queryByRole('heading', { name: 'Payment verification' })).toBeNull();
    });

    it('Verify on a card verifies the payment and does not open the order', async () => {
      const verify = makeOrder({ paymentMethod: 'jazzcash', paymentStatus: 'verification_pending', hasPaymentReceipt: true });
      const { container } = renderBoard([verify]);

      fireEvent.click(within(within(desktop(container)).getByTestId(`order-card-${verify.id}`)).getByRole('button', { name: /Verify/ }));

      await waitFor(() => expect(mocks.verifyPaymentAsync).toHaveBeenCalledWith(verify.id));
      expect(mocks.openOrderDetail).not.toHaveBeenCalled();
    });

    it('Reject asks for a reason, then rejects the payment with it', async () => {
      const verify = makeOrder({ paymentMethod: 'jazzcash', paymentStatus: 'verification_pending', hasPaymentReceipt: true });
      const { container } = renderBoard([verify]);

      fireEvent.click(within(within(desktop(container)).getByTestId(`order-card-${verify.id}`)).getByRole('button', { name: 'Reject' }));
      const reject = await screen.findByRole('button', { name: 'Reject Payment' });
      expect((reject as HTMLButtonElement).disabled).toBe(true);
      expect(mocks.rejectPaymentAsync).not.toHaveBeenCalled();

      fireEvent.change(screen.getByLabelText(/Reason/), { target: { value: 'Amount does not match' } });
      fireEvent.click(screen.getByRole('button', { name: 'Reject Payment' }));

      await waitFor(() => expect(mocks.rejectPaymentAsync).toHaveBeenCalledWith({ id: verify.id, reason: 'Amount does not match' }));
    });

    it('an order still awaiting its receipt has no forward arrow, only cancel', () => {
      const receipt = makeOrder({ paymentMethod: 'jazzcash', paymentStatus: 'awaiting_receipt' });
      const { container } = renderBoard([receipt]);
      const card = within(desktop(container)).getByTestId(`order-card-${receipt.id}`);

      expect(within(card).queryByRole('button', { name: /Confirm|Start preparing|Mark ready|Mark delivered/ })).toBeNull();
      expect(within(card).getByRole('button', { name: 'Cancel order' })).toBeTruthy();
    });
  });

  describe('forward arrow', () => {
    const arrowLabels: Array<[Order['status'], string]> = [['new', 'Confirm'], ['confirmed', 'Start preparing'], ['preparing', 'Mark ready'], ['ready', 'Mark delivered']];

    it.each(arrowLabels)('a %s order shows the arrow "%s"', (status, label) => {
      const order = makeOrder({ status });
      const { container } = renderBoard([order]);

      expect(within(within(desktop(container)).getByTestId(`order-card-${order.id}`)).getByRole('button', { name: label })).toBeTruthy();
    });

    it('uses the right word to finish a pickup and a dine-in order', () => {
      const pickup = makeOrder({ status: 'ready', fulfillmentType: 'pickup' });
      const dineIn = makeOrder({ status: 'ready', fulfillmentType: 'dine_in', tableNumber: '2', paymentMethod: 'cash', paymentStatus: 'paid' });
      const { container } = renderBoard([pickup, dineIn]);
      const board = within(desktop(container));

      expect(within(board.getByTestId(`order-card-${pickup.id}`)).getByRole('button', { name: 'Mark collected' })).toBeTruthy();
      expect(within(board.getByTestId(`order-card-${dineIn.id}`)).getByRole('button', { name: 'Mark served' })).toBeTruthy();
    });

    it('a finished order has no arrow and no cancel', () => {
      const done = makeOrder({ status: 'completed', paymentStatus: 'paid' });
      const { container } = renderBoard([done]);
      const card = within(desktop(container)).getByTestId(`order-card-${done.id}`);

      expect(within(card).queryByRole('button', { name: /Confirm|Start preparing|Mark/ })).toBeNull();
      expect(within(card).queryByRole('button', { name: 'Cancel order' })).toBeNull();
    });

    it('Confirm asks once, then confirms the order', async () => {
      const order = makeOrder();
      const { container } = renderBoard([order]);

      fireEvent.click(within(within(desktop(container)).getByTestId(`order-card-${order.id}`)).getByRole('button', { name: 'Confirm' }));
      fireEvent.click(await screen.findByRole('button', { name: 'Yes, Confirm Order' }));

      await waitFor(() => expect(mocks.confirmOrderAsync).toHaveBeenCalledWith(order.id));
    });

    it('Start preparing and Mark ready act at once', async () => {
      const confirmed = makeOrder({ status: 'confirmed' });
      const preparing = makeOrder({ status: 'preparing' });
      const { container } = renderBoard([confirmed, preparing]);
      const board = within(desktop(container));

      fireEvent.click(within(board.getByTestId(`order-card-${confirmed.id}`)).getByRole('button', { name: 'Start preparing' }));
      await waitFor(() => expect(mocks.startPreparingAsync).toHaveBeenCalledWith(confirmed.id));
      expect(mocks.markReadyAsync).not.toHaveBeenCalled();

      fireEvent.click(within(board.getByTestId(`order-card-${preparing.id}`)).getByRole('button', { name: 'Mark ready' }));
      await waitFor(() => expect(mocks.markReadyAsync).toHaveBeenCalledWith(preparing.id));
    });

    it('Mark delivered asks first, then completes the order', async () => {
      const ready = makeOrder({ status: 'ready' });
      const { container } = renderBoard([ready]);

      fireEvent.click(within(within(desktop(container)).getByTestId(`order-card-${ready.id}`)).getByRole('button', { name: 'Mark delivered' }));
      expect(mocks.completeOrderAsync).not.toHaveBeenCalled();
      fireEvent.click(await screen.findByRole('button', { name: 'Mark Delivered' }));

      await waitFor(() => expect(mocks.completeOrderAsync).toHaveBeenCalledWith(ready.id));
    });

    it('a dine-in cash order that is not paid yet can still be served from the arrow', async () => {
      const ready = makeOrder({ status: 'ready', fulfillmentType: 'dine_in', tableNumber: '3', paymentMethod: 'cash', paymentStatus: 'pending' });
      const { container } = renderBoard([ready]);

      fireEvent.click(within(within(desktop(container)).getByTestId(`order-card-${ready.id}`)).getByRole('button', { name: 'Mark served' }));

      expect(mocks.toastError).not.toHaveBeenCalled();
      fireEvent.click(await screen.findByRole('button', { name: 'Mark Served' }));
      await waitFor(() => expect(mocks.completeOrderAsync).toHaveBeenCalledWith(ready.id));
    });

    it('Skip to ready starts preparing first and then marks the order ready, in that order', async () => {
      const order = makeOrder({ status: 'confirmed' });
      const calls: string[] = [];
      mocks.startPreparingAsync.mockImplementation(async () => { calls.push('preparing'); });
      mocks.markReadyAsync.mockImplementation(async () => { calls.push('ready'); });
      const { container } = renderBoard([order]);

      fireEvent.click(within(within(desktop(container)).getByTestId(`order-card-${order.id}`)).getByRole('button', { name: 'Skip to ready' }));

      await waitFor(() => expect(calls).toEqual(['preparing', 'ready']));
      expect(mocks.toastSuccess).toHaveBeenCalledWith(expect.stringContaining('marked ready'));
    });

    it('only a confirmed order has the skip button', () => {
      const [fresh, preparing] = [makeOrder(), makeOrder({ status: 'preparing' })];
      const { container } = renderBoard([fresh, preparing]);

      expect(within(desktop(container)).queryAllByRole('button', { name: 'Skip to ready' })).toHaveLength(0);
    });

    it('if the first step fails the second never runs and the error is shown', async () => {
      const order = makeOrder({ status: 'confirmed' });
      mocks.startPreparingAsync.mockRejectedValue(new Error('Kitchen is closed'));
      const { container } = renderBoard([order]);

      fireEvent.click(within(within(desktop(container)).getByTestId(`order-card-${order.id}`)).getByRole('button', { name: 'Skip to ready' }));

      await waitFor(() => expect(mocks.toastError).toHaveBeenCalledWith('Kitchen is closed'));
      expect(mocks.markReadyAsync).not.toHaveBeenCalled();
    });

    it('the X cancels the order after a reason is given', async () => {
      const order = makeOrder({ status: 'preparing' });
      const { container } = renderBoard([order]);

      fireEvent.click(within(within(desktop(container)).getByTestId(`order-card-${order.id}`)).getByRole('button', { name: 'Cancel order' }));
      fireEvent.change(await screen.findByPlaceholderText(/Customer cancelled order/), { target: { value: 'Out of stock' } });
      fireEvent.click(screen.getByRole('button', { name: 'Confirm Cancellation' }));

      await waitFor(() => expect(mocks.cancelOrderAsync).toHaveBeenCalledWith({ id: order.id, reason: 'Out of stock' }));
    });
  });
});
