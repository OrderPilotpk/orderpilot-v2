import { describe, expect, it } from 'vitest';
import { KANBAN_COLUMNS, orderSourceLabel } from '../features/orders/OrdersKanban';

describe('OrdersKanban source labels', () => {
  it('renders web, QR, and WhatsApp sources distinctly', () => {
    expect(orderSourceLabel('web')).toBe('Web Storefront');
    expect(orderSourceLabel('qr_menu')).toBe('QR Menu');
    expect(orderSourceLabel('whatsapp')).toBe('WhatsApp');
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
