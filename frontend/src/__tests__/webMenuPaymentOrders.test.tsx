// @vitest-environment jsdom
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { cleanup, render, screen, within } from '@testing-library/react';
import { MemoryRouter } from 'react-router-dom';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import type { Order } from '../types';

const mocks = vi.hoisted(() => ({ order: null as any }));

vi.mock('sonner', () => ({ toast: { success: vi.fn(), error: vi.fn() } }));
vi.mock('../store/ui.store', () => ({ useUIStore: () => ({ orderDetailOpen: true, selectedOrderId: 'o1', closeOrderDetail: vi.fn() }) }));
vi.mock('../store/workspace.store', () => ({ useWorkspaceStore: (selector: (s: unknown) => unknown) => selector({ currentUser: { role: 'owner' } }) }));
vi.mock('../hooks/useOrders', () => ({
  useOrders: () => ({
    orders: [mocks.order], confirmOrderAsync: vi.fn(), unconfirmOrderAsync: vi.fn(), startPreparingAsync: vi.fn(), markReadyAsync: vi.fn(),
    completeOrderAsync: vi.fn(), cancelOrderAsync: vi.fn(), verifyPaymentAsync: vi.fn(), isVerifyingPayment: false, settleCashPayment: vi.fn(),
    isSettlingCash: false, rejectPaymentAsync: vi.fn(), isRejectingPayment: false,
  }),
}));
vi.mock('../api/orders.api', () => ({
  ordersApi: { getOrderById: vi.fn(async () => mocks.order), getReceiptBlob: vi.fn(async () => new Blob(['x'], { type: 'image/jpeg' })) },
}));

import { OrderBoardCard, paymentBadgeFor } from '../features/orders/OrderBoardCard';
import { OrderDetailDrawer } from '../features/orders/OrderDetailDrawer';
import { canConfirmOrder, getOrderActions, nextBoardAction } from '../features/orders/orderActionPolicy';

function makeOrder(over: Partial<Order> = {}): Order {
  return {
    id: 'o1', orderNumber: 'OP-2001', customerId: 'c1', customerName: 'Sara Khan', customerPhone: '+923001234567', deliveryAddress: 'House 1', area: 'Latifabad',
    status: 'new', paymentStatus: 'awaiting_receipt', paymentMethod: 'jazzcash', fulfillmentType: 'delivery', source: 'web',
    items: [{ id: 'i1', menuItemId: 'm1', name: 'Zinger Burger', price: 550, quantity: 1 }],
    subtotal: 550, deliveryFee: 150, discount: 0, total: 700, hasConversation: false,
    createdAt: new Date().toISOString(), updatedAt: new Date().toISOString(), ...over,
  } as Order;
}

function mount() {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
  return render(<QueryClientProvider client={client}><MemoryRouter><OrderDetailDrawer /></MemoryRouter></QueryClientProvider>);
}

describe('web menu orders paid with JazzCash, EasyPaisa or bank transfer', () => {
  beforeEach(() => {
    (URL as any).createObjectURL = vi.fn(() => 'blob:receipt');
    (URL as any).revokeObjectURL = vi.fn();
  });
  afterEach(() => cleanup());

  it('waiting for a screenshot: says so, staff cannot confirm, and the reason is shown', async () => {
    mocks.order = makeOrder();
    expect(paymentBadgeFor(mocks.order).label).toBe('Waiting for payment screenshot');
    expect(canConfirmOrder(mocks.order).allowed).toBe(false);
    expect(nextBoardAction(mocks.order)).toBeNull();

    mount();
    const note = await screen.findByTestId('order-payment-note');
    expect(note.textContent).toContain('Waiting for payment screenshot');
    expect((screen.getByTestId('order-primary-action') as HTMLButtonElement).disabled).toBe(true);
    expect(screen.getByText(/Waiting for the customer to send a payment screenshot/)).toBeTruthy();
  });

  it('screenshot received: shows the receipt with Verify and Reject', async () => {
    mocks.order = makeOrder({ paymentStatus: 'verification_pending', hasPaymentReceipt: true });
    expect(paymentBadgeFor(mocks.order).label).toBe('Screenshot received: verify');
    const actions = getOrderActions(mocks.order, { role: 'owner' });
    expect(actions.primaryAction?.key).toBe('verify_payment');
    expect(actions.dangerActions.map((a) => a.key)).toContain('reject_payment');

    mount();
    const note = await screen.findByTestId('order-payment-note');
    expect(note.textContent).toContain('Screenshot received: verify');
    expect(await screen.findByAltText('Payment receipt')).toBeTruthy();
    expect(screen.getByRole('button', { name: 'Verify Payment' })).toBeTruthy();
    expect(screen.getByRole('button', { name: 'Reject Payment' })).toBeTruthy();
  });

  it('a PDF receipt is recognised from the server kind, not from any storage path', async () => {
    mocks.order = makeOrder({ paymentStatus: 'verification_pending', hasPaymentReceipt: true, paymentReceiptKind: 'pdf' });
    expect('paymentReceiptPath' in mocks.order).toBe(false);
    mount();
    expect(await screen.findByText('PDF document')).toBeTruthy();
    expect(screen.queryByAltText('Payment receipt')).toBeNull();
  });

  it('on the board card: Verify and Reject are offered for a received screenshot', () => {
    render(<OrderBoardCard order={makeOrder({ paymentStatus: 'verification_pending', hasPaymentReceipt: true })} actions={{ onVerifyPayment: vi.fn(), onRejectPayment: vi.fn() }} />);
    const card = within(screen.getByTestId('order-card-o1'));
    expect(card.getByRole('button', { name: 'Verify' })).toBeTruthy();
    expect(card.getByRole('button', { name: 'Reject' })).toBeTruthy();
  });

  it('rejected: waiting for a new screenshot, still cannot be confirmed', async () => {
    mocks.order = makeOrder({ paymentStatus: 'rejected', paymentRejectionReason: 'Amount does not match' });
    expect(canConfirmOrder(mocks.order).allowed).toBe(false);
    expect(canConfirmOrder(mocks.order).reason).toMatch(/new screenshot/);

    mount();
    const note = await screen.findByTestId('order-payment-note');
    expect(note.textContent).toContain('Payment rejected: waiting for a new screenshot');
    expect(screen.getByText(/Amount does not match/)).toBeTruthy();
  });

  it('WhatsApp orders keep their receipt wording', () => {
    const wa = makeOrder({ source: 'whatsapp' });
    expect(paymentBadgeFor(wa).label).toBe('Awaiting receipt');
    expect(canConfirmOrder(wa).reason).toMatch(/receipt/);
  });
});
