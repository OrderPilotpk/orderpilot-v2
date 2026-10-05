// @vitest-environment happy-dom

import { render, screen } from '@testing-library/react';
import { describe, expect, it } from 'vitest';
import { KitchenOrderCard } from '../features/kitchen/KitchenOrderCard';
import { Order } from '../types';

const order: Order = {
  id: 'order-1',
  orderNumber: '#OP-001',
  customerId: 'customer-1',
  customerName: 'Table Guest',
  customerPhone: '03001234567',
  status: 'new',
  items: [{
    id: 'item-1',
    menuItemId: 'menu-1',
    name: 'Chicken Burger',
    price: 900,
    quantity: 1,
    specialInstructions: 'NO ONION — EXTRA SPICY',
  }],
  subtotal: 900,
  deliveryFee: 0,
  discount: 0,
  total: 900,
  paymentMethod: 'cod',
  paymentStatus: 'pending',
  createdAt: '2026-10-05T10:00:00Z',
  updatedAt: '2026-10-05T10:00:00Z',
  source: 'qr_menu',
  fulfillmentType: 'dine_in',
  tableNumber: '07',
  deliveryAddress: '',
  area: '',
};

describe('KitchenOrderCard', () => {
  it('renders item instructions in a prominent warning block', () => {
    render(<KitchenOrderCard order={order} />);

    expect(screen.getByText('SPECIAL INSTRUCTION')).toBeTruthy();
    expect(screen.getByText('NO ONION — EXTRA SPICY')).toBeTruthy();
  });
});
