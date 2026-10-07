import { describe, expect, it } from 'vitest';
import { ATTENTION_COLUMNS, getAttentionOrders, KANBAN_COLUMNS, orderSourceLabel } from '../features/orders/OrdersKanban';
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
    expect(KANBAN_COLUMNS.map((column) => column.title)).not.toContain('Awaiting Receipt');
    expect(KANBAN_COLUMNS.map((column) => column.title)).not.toContain('Payment Verification');
    expect(KANBAN_COLUMNS.map((column) => column.title)).not.toContain('Cancelled');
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
    expect(ATTENTION_COLUMNS.awaiting_receipt.title).toBe('Awaiting Receipt');
    expect(ATTENTION_COLUMNS.verification_pending.title).toBe('Payment Verification');
    expect(KANBAN_COLUMNS.map((column) => column.title)).not.toContain('Awaiting Receipt');
    expect(KANBAN_COLUMNS.map((column) => column.title)).not.toContain('Payment Verification');
  });

  it('selects only the active payment attention condition and excludes cancelled orders', () => {
    const orders = [
      order('receipt', 'awaiting_receipt'),
      order('verify', 'verification_pending'),
      order('paid', 'paid'),
      order('cancelled-receipt', 'awaiting_receipt', 'cancelled'),
    ];
    expect(getAttentionOrders(orders, 'awaiting_receipt').map((item) => item.id)).toEqual(['receipt']);
    expect(getAttentionOrders(orders, 'verification_pending').map((item) => item.id)).toEqual(['verify']);
  });
});
