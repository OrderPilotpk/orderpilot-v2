import { describe, expect, it } from 'vitest';
import { ATTENTION_COLUMNS, CANCELLED_COLUMN, KANBAN_COLUMNS, PAYMENT_LANES, orderSourceLabel } from '../features/orders/OrdersKanban';
import { getQuickViewOrders } from '../features/orders/orderPresentation';
import type { Order } from '../types';

describe('OrdersKanban source labels', () => {
  it('renders web, QR, and WhatsApp sources distinctly', () => {
    expect(orderSourceLabel('web')).toBe('Web Storefront');
    expect(orderSourceLabel('qr_menu')).toBe('QR Menu');
    expect(orderSourceLabel('whatsapp')).toBe('WhatsApp');
    expect(orderSourceLabel('manual')).toBe('Manual');
  });
});

describe('OrdersKanban lifecycle lanes', () => {
  it('contains only the five operational lifecycle columns', () => {
    expect(KANBAN_COLUMNS.map((column) => column.title)).toEqual([
      'New', 'Confirmed', 'Preparing', 'Ready', 'Completed',
    ]);
    expect(KANBAN_COLUMNS.map((column) => column.title)).not.toContain('Awaiting receipt');
    expect(KANBAN_COLUMNS.map((column) => column.title)).not.toContain('Payment verification');
    expect(KANBAN_COLUMNS.map((column) => column.title)).not.toContain('Cancelled');
  });
});

describe('OrdersKanban payment lanes', () => {
  it('puts awaiting receipt and payment verification on the board, in front of the kitchen stages', () => {
    expect(PAYMENT_LANES.map((lane) => lane.id)).toEqual(['awaiting_receipt', 'verification_pending']);
    expect(PAYMENT_LANES.map((lane) => lane.title)).toEqual(['Awaiting receipt', 'Payment verification']);
    expect(KANBAN_COLUMNS.map((column) => column.id)).not.toContain('awaiting_receipt');
  });
});

describe('OrdersKanban attention lanes', () => {
  const order = (id: string, paymentStatus: Order['paymentStatus'], status: Order['status'] = 'new') => ({
    id,
    orderNumber: id,
    customerId: 'customer',
    customerName: 'Guest',
    customerPhone: '',
    deliveryAddress: '',
    area: 'Clifton',
    status,
    paymentStatus,
    paymentMethod: 'cod',
    fulfillmentType: 'delivery',
    source: 'web',
    items: [],
    subtotal: 0,
    deliveryFee: 0,
    discount: 0,
    total: 0,
    createdAt: '2026-01-01T00:00:00Z',
    updatedAt: '2026-01-01T00:00:00Z',
  } as Order);

  it('uses separate, standard-width attention lane configs', () => {
    expect(Object.keys(ATTENTION_COLUMNS)).toEqual(['awaiting_receipt', 'verification_pending', 'rejected', 'failed']);
    expect(ATTENTION_COLUMNS.awaiting_receipt.title).toBe('Awaiting receipt');
    expect(ATTENTION_COLUMNS.verification_pending.title).toBe('Payment verification');
    expect(KANBAN_COLUMNS.map((column) => column.title)).not.toContain('Awaiting receipt');
    expect(KANBAN_COLUMNS.map((column) => column.title)).not.toContain('Payment verification');
  });

  it('keeps payment quick-view counts and rendered membership aligned with cancelled orders excluded', () => {
    const orders = [
      order('receipt', 'awaiting_receipt'),
      order('verify', 'verification_pending'),
      order('paid', 'paid'),
      order('cancelled-receipt', 'awaiting_receipt', 'cancelled'),
    ];
    expect(getQuickViewOrders(orders, 'awaiting_receipt').map((item) => item.id)).toEqual(['receipt']);
    expect(getQuickViewOrders(orders, 'verification_pending').map((item) => item.id)).toEqual(['verify']);
    expect(getQuickViewOrders(orders, 'cancelled').map((item) => item.id)).toEqual(['cancelled-receipt']);
  });

  it('excludes cancelled rejected and failed payments from their payment quick views', () => {
    const orders = [
      order('active-rejected', 'rejected'),
      order('cancelled-rejected', 'rejected', 'cancelled'),
      order('active-failed', 'failed'),
      order('cancelled-failed', 'failed', 'cancelled'),
    ];

    expect(getQuickViewOrders(orders, 'rejected').map((item) => item.id)).toEqual(['active-rejected']);
    expect(getQuickViewOrders(orders, 'failed').map((item) => item.id)).toEqual(['active-failed']);
    expect(getQuickViewOrders(orders, 'cancelled').map((item) => item.id)).toEqual(['cancelled-rejected', 'cancelled-failed']);
    expect(CANCELLED_COLUMN.description).toBe('Cancelled orders');
  });
});
