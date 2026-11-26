// @vitest-environment jsdom
import { afterEach, describe, expect, it, vi } from 'vitest';
import { cleanup, fireEvent, render, screen } from '@testing-library/react';
import type { Order } from '../types';

const mocks = vi.hoisted(() => ({ openOrderDetail: vi.fn(), fn: vi.fn() }));
vi.mock('sonner', () => ({ toast: { error: vi.fn(), success: vi.fn() } }));
vi.mock('../hooks/useOrders', () => ({
  useOrders: () => ({
    confirmOrderAsync: mocks.fn, startPreparingAsync: mocks.fn, markReadyAsync: mocks.fn, completeOrderAsync: mocks.fn,
    cancelOrderAsync: mocks.fn, unconfirmOrderAsync: mocks.fn, verifyPaymentAsync: mocks.fn, rejectPaymentAsync: mocks.fn, orders: [],
  }),
}));
vi.mock('../store/ui.store', () => ({ useUIStore: () => ({ openOrderDetail: mocks.openOrderDetail }) }));
vi.mock('../store/dateFilter.store', () => ({ useDateFilterStore: () => ({ isDateInFilter: () => true }) }));
vi.mock('../store/workspace.store', () => ({ useWorkspaceStore: (selector: (s: any) => unknown) => selector({ currentUser: { role: 'owner' } }) }));

import { OrdersKanban } from '../features/orders/OrdersKanban';

const order = (n: number): Order => ({
  id: `o${n}`, orderNumber: `OP-${1000 + n}`, customerId: 'c1', customerName: `Customer ${n}`, customerPhone: '+923001234567',
  deliveryAddress: 'House 34', area: 'Qasimabad', status: 'new', paymentStatus: 'pending', paymentMethod: 'cod', fulfillmentType: 'delivery', source: 'whatsapp',
  items: [{ id: 'i1', menuItemId: 'm1', name: 'Zinger Burger', price: 550, quantity: 2 }], subtotal: 1100, deliveryFee: 0, discount: 0, total: 1100,
  createdAt: new Date().toISOString(), updatedAt: new Date().toISOString(),
} as Order);

afterEach(() => { cleanup(); mocks.openOrderDetail.mockClear(); });

describe('Order cards on the board: a container with separate controls', () => {
  it('has no button or link inside another button, and no card carries role=button', () => {
    const { container } = render(<OrdersKanban ordersOverride={[order(1), order(2)]} />);

    for (const outer of Array.from(container.querySelectorAll('[role="button"]'))) {
      expect(outer.querySelector('button, a, [role="button"]'), 'a [role=button] must not contain another control').toBeNull();
    }
    for (const card of Array.from(container.querySelectorAll('[data-testid^="order-card-o"]'))) {
      expect(card.closest('[role="button"]')).toBeNull();
      expect(card.closest('button')).toBeNull();
    }
  });

  it('the order number is its own button that opens the order, and a click on the slip still does', () => {
    const { container } = render(<OrdersKanban ordersOverride={[order(1)]} />);

    const open = screen.getAllByTitle('Open this order')[0];
    expect(open.tagName).toBe('BUTTON');
    fireEvent.click(open);
    expect(mocks.openOrderDetail).toHaveBeenCalledWith('o1');

    mocks.openOrderDetail.mockClear();
    fireEvent.click(container.querySelector('[data-testid="order-card-o1"]') as HTMLElement);
    expect(mocks.openOrderDetail).toHaveBeenCalledWith('o1');
  });
});
