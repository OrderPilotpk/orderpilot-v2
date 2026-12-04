// @vitest-environment jsdom
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { cleanup, render, screen } from '@testing-library/react';
import { MemoryRouter } from 'react-router-dom';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import type { Order } from '../types';

const mocks = vi.hoisted(() => ({ listed: null as any, fetched: null as any }));

vi.mock('sonner', () => ({ toast: { success: vi.fn(), error: vi.fn() } }));
vi.mock('../store/ui.store', () => ({ useUIStore: () => ({ orderDetailOpen: true, selectedOrderId: 'o1', closeOrderDetail: vi.fn() }) }));
vi.mock('../store/workspace.store', () => ({ useWorkspaceStore: (selector: (s: unknown) => unknown) => selector({ currentUser: { role: 'owner' } }) }));
vi.mock('../hooks/useOrders', () => ({
  useOrders: () => ({
    orders: [mocks.listed], confirmOrderAsync: vi.fn(), unconfirmOrderAsync: vi.fn(), startPreparingAsync: vi.fn(), markReadyAsync: vi.fn(),
    completeOrderAsync: vi.fn(), cancelOrderAsync: vi.fn(), verifyPaymentAsync: vi.fn(), isVerifyingPayment: false, settleCashPayment: vi.fn(),
    isSettlingCash: false, rejectPaymentAsync: vi.fn(), isRejectingPayment: false,
  }),
}));
vi.mock('../api/orders.api', () => ({
  ordersApi: { getOrderById: vi.fn(async () => mocks.fetched), getReceiptBlob: vi.fn(async () => ({ blob: new Blob(['x'], { type: 'image/jpeg' }) })) },
}));

import { OrderDetailDrawer, isNewer, newestOrder } from '../features/orders/OrderDetailDrawer';

function makeOrder(over: Partial<Order> = {}): Order {
  return {
    id: 'o1', orderNumber: 'OP-0003', customerId: 'c1', customerName: 'kebad', customerPhone: '+923001234567', deliveryAddress: 'House 1', area: 'Latifabad',
    status: 'new', paymentStatus: 'awaiting_receipt', paymentMethod: 'jazzcash', fulfillmentType: 'delivery', source: 'whatsapp', hasPaymentReceipt: false,
    items: [{ id: 'i1', menuItemId: 'm1', name: 'Chicken Pulao', price: 550, quantity: 1 }],
    subtotal: 550, deliveryFee: 150, discount: 0, total: 700,
    createdAt: '2026-12-04T15:00:00Z', updatedAt: '2026-12-04T15:00:00Z', ...over,
  } as Order;
}

/**
 * The customer sends the payment receipt on WhatsApp after the owner already opened the order once. The board card showed the new state but
 * the drawer kept the copy fetched earlier (the app keeps fetched data "fresh" for 5 minutes) until the page was reloaded.
 */
describe('order drawer shows the newest state of the order', () => {
  beforeEach(() => {
    (URL as any).createObjectURL = vi.fn(() => 'blob:receipt');
    (URL as any).revokeObjectURL = vi.fn();
  });
  afterEach(() => cleanup());

  it('a receipt that arrived after the drawer first loaded the order is shown at once, not after a reload', async () => {
    const stale = makeOrder();
    const newer = makeOrder({ paymentStatus: 'verification_pending', hasPaymentReceipt: true, updatedAt: '2026-12-04T15:01:00Z' });
    mocks.listed = newer;      // what the board polled
    mocks.fetched = newer;     // what the server says now

    const client = new QueryClient({ defaultOptions: { queries: { retry: false, staleTime: 5 * 60_000 } } });
    client.setQueryData(['order', 'o1'], stale);   // the copy kept from the earlier open
    render(<QueryClientProvider client={client}><MemoryRouter><OrderDetailDrawer /></MemoryRouter></QueryClientProvider>);

    expect(await screen.findByText('Photo')).toBeTruthy();
    expect(screen.queryByText('None yet')).toBeNull();
    expect(screen.queryByText('Waiting for receipt')).toBeNull();
  });

  it('an order with no receipt yet still says so', async () => {
    mocks.listed = makeOrder();
    mocks.fetched = makeOrder();
    const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
    render(<QueryClientProvider client={client}><MemoryRouter><OrderDetailDrawer /></MemoryRouter></QueryClientProvider>);

    expect(await screen.findByText('None yet')).toBeTruthy();
  });
});

describe('newestOrder', () => {
  const older = { id: 'o1', updatedAt: '2026-12-04T15:00:00Z', tag: 'older' };
  const later = { id: 'o1', updatedAt: '2026-12-04T15:01:00Z', tag: 'later' };

  it('takes the later of the two, the fetched one when they are the same age, and whichever exists', () => {
    expect(newestOrder(older, later)?.tag).toBe('later');
    expect(newestOrder(later, older)?.tag).toBe('later');
    expect(newestOrder(older, { ...older, tag: 'listed' })?.tag).toBe('older');
    expect(newestOrder(undefined, later)?.tag).toBe('later');
    expect(newestOrder(older, undefined)?.tag).toBe('older');
    expect(newestOrder(undefined, undefined)).toBeUndefined();
  });

  it('a missing or unreadable time is never "later", so a readable one wins over it', () => {
    expect(isNewer('2026-12-04T15:01:00Z', undefined)).toBe(true);
    expect(isNewer(undefined, '2026-12-04T15:00:00Z')).toBe(false);
    expect(isNewer('nonsense', '2026-12-04T15:00:00Z')).toBe(false);
    expect(newestOrder({ updatedAt: 'nonsense' }, { updatedAt: '2026-12-04T15:00:00Z' })?.updatedAt).toBe('2026-12-04T15:00:00Z');
    expect(newestOrder({ updatedAt: '2026-12-04T15:00:00Z' }, { updatedAt: 'nonsense' })?.updatedAt).toBe('2026-12-04T15:00:00Z');
  });
});
