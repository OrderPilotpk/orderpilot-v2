import { describe, expect, it } from 'vitest';
import { orderSourceLabel } from '../features/orders/OrdersKanban';

describe('OrdersKanban source labels', () => {
  it('renders web, QR, and WhatsApp sources distinctly', () => {
    expect(orderSourceLabel('web')).toBe('Web Storefront');
    expect(orderSourceLabel('qr_menu')).toBe('QR Menu');
    expect(orderSourceLabel('whatsapp')).toBe('WhatsApp');
  });
});
