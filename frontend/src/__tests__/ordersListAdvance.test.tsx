// @vitest-environment jsdom
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';
import type { Order } from '../types';

const mocks = vi.hoisted(() => ({
  orders: [] as unknown[],
  openOrderDetail: vi.fn(),
  confirmOrderAsync: vi.fn().mockResolvedValue({}),
  unconfirmOrderAsync: vi.fn().mockResolvedValue({}),
  startPreparingAsync: vi.fn().mockResolvedValue({}),
  markReadyAsync: vi.fn().mockResolvedValue({}),
  completeOrderAsync: vi.fn().mockResolvedValue({}),
  toastError: vi.fn(),
  toastSuccess: vi.fn(),
}));

vi.mock('sonner', () => ({ toast: { success: mocks.toastSuccess, error: mocks.toastError } }));
vi.mock('../hooks/useOrders', () => ({
  useOrders: () => ({
    orders: mocks.orders, isLoading: false, error: null,
    confirmOrderAsync: mocks.confirmOrderAsync,
    unconfirmOrderAsync: mocks.unconfirmOrderAsync,
    startPreparingAsync: mocks.startPreparingAsync,
    markReadyAsync: mocks.markReadyAsync,
    completeOrderAsync: mocks.completeOrderAsync,
  }),
}));
vi.mock('../store/ui.store', () => ({ useUIStore: () => ({ openOrderDetail: mocks.openOrderDetail }) }));
vi.mock('../store/dateFilter.store', () => ({ useDateFilterStore: () => ({ isDateInFilter: () => true }) }));

import { OrdersTable } from '../features/orders/OrdersTable';

const make = (over: Partial<Order>): Order => ({
  id: 'o', orderNumber: '#1', customerId: 'c', customerName: 'Sara Khan', customerPhone: '03110139271', deliveryAddress: '', area: '',
  status: 'new', items: [], subtotal: 500, deliveryFee: 0, discount: 0, total: 500, paymentMethod: 'cod', paymentStatus: 'pending',
  createdAt: new Date().toISOString(), updatedAt: new Date().toISOString(), source: 'web', fulfillmentType: 'pickup', ...over,
} as Order);

describe('Orders list: next step on each row', () => {
  beforeEach(() => {
    vi.clearAllMocks();
    mocks.orders = [];
  });
  afterEach(() => cleanup());

  it('confirms a new order after one confirmation', async () => {
    mocks.orders = [make({ id: 'n1', status: 'new' })];
    render(<OrdersTable />);
    fireEvent.click(screen.getByRole('button', { name: 'Confirm, order #1' }));
    expect(mocks.confirmOrderAsync).not.toHaveBeenCalled();
    fireEvent.click(await screen.findByRole('button', { name: 'Yes, confirm order' }));
    await waitFor(() => expect(mocks.confirmOrderAsync).toHaveBeenCalledWith('n1'));
  });

  it('starts preparing and marks ready in one press each, with no extra dialog', async () => {
    mocks.orders = [make({ id: 'c1', orderNumber: '#2', status: 'confirmed' }), make({ id: 'p1', orderNumber: '#3', status: 'preparing' })];
    render(<OrdersTable />);
    fireEvent.click(screen.getByRole('button', { name: 'Start preparing, order #2' }));
    await waitFor(() => expect(mocks.startPreparingAsync).toHaveBeenCalledWith('c1'));
    fireEvent.click(screen.getByRole('button', { name: 'Mark ready, order #3' }));
    await waitFor(() => expect(mocks.markReadyAsync).toHaveBeenCalledWith('p1'));
  });

  it('finishes a ready pickup order only after the owner confirms, with wording for pickup', async () => {
    mocks.orders = [make({ id: 'r1', orderNumber: '#4', status: 'ready', fulfillmentType: 'pickup' })];
    render(<OrdersTable />);
    fireEvent.click(screen.getByRole('button', { name: 'Mark collected, order #4' }));
    expect(mocks.completeOrderAsync).not.toHaveBeenCalled();
    expect(await screen.findByText('Confirm this order has been collected?')).toBeTruthy();
    fireEvent.click(screen.getByRole('button', { name: 'Mark collected' }));
    await waitFor(() => expect(mocks.completeOrderAsync).toHaveBeenCalledWith('r1'));
  });

  it('lets staff serve an unpaid dine-in cash order after confirming: payment is settled at table level', async () => {
    mocks.orders = [make({ id: 'd1', orderNumber: '#5', status: 'ready', fulfillmentType: 'dine_in', tableNumber: '3', paymentMethod: 'cash', paymentStatus: 'pending' })];
    render(<OrdersTable />);
    fireEvent.click(screen.getByRole('button', { name: 'Mark served, order #5' }));
    expect(mocks.toastError).not.toHaveBeenCalled();
    fireEvent.click(await screen.findByRole('button', { name: 'Mark served' }));
    await waitFor(() => expect(mocks.completeOrderAsync).toHaveBeenCalledWith('d1'));
  });

  it('shows a payment held for checking as "Check payment", which opens the order instead of moving it on', () => {
    mocks.orders = [make({ id: 'h1', orderNumber: '#6', status: 'new', paymentMethod: 'jazzcash', paymentStatus: 'verification_pending' })];
    render(<OrdersTable />);
    fireEvent.click(screen.getByRole('button', { name: 'Check payment, order #6' }));
    expect(mocks.openOrderDetail).toHaveBeenCalledWith('h1');
    expect(mocks.confirmOrderAsync).not.toHaveBeenCalled();
  });

  it('shows no button for a finished or cancelled order', () => {
    mocks.orders = [make({ id: 'f1', orderNumber: '#7', status: 'completed' }), make({ id: 'f2', orderNumber: '#8', status: 'cancelled' })];
    render(<OrdersTable />);
    expect(screen.queryByTestId('order-advance-f1')).toBeNull();
    expect(screen.queryByTestId('order-advance-f2')).toBeNull();
    expect(screen.getAllByText('Done')).toHaveLength(2);
  });

  it('shows the same button under each chit on a phone', () => {
    const original = window.matchMedia;
    window.matchMedia = ((query: string) => ({ matches: false, media: query, addEventListener: vi.fn(), removeEventListener: vi.fn() })) as unknown as typeof window.matchMedia;
    try {
      mocks.orders = [make({ id: 'm1', orderNumber: '#9', status: 'confirmed' })];
      render(<OrdersTable />);
      expect(screen.getByTestId('orders-chit-list')).toBeTruthy();
      fireEvent.click(screen.getByRole('button', { name: 'Start preparing, order #9' }));
      expect(mocks.startPreparingAsync).toHaveBeenCalledWith('m1');
    } finally {
      window.matchMedia = original;
    }
  });
});
