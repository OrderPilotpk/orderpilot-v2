// @vitest-environment happy-dom
import { cleanup, render, screen } from '@testing-library/react';
import { afterEach, describe, expect, it } from 'vitest';
import { KitchenOrderCard } from '../features/kitchen/KitchenOrderCard';
import { KitchenOrder } from '../api/kitchen.api';

const kitchenOrder: KitchenOrder = {
  id: 'order-1', orderNumber: '#OP-001', status: 'ready', fulfillmentType: 'dine_in',
  tableNumber: '07', source: 'qr_menu', placedAt: '2026-10-05T10:00:00Z',
  createdAt: '2026-10-05T10:00:00Z', orderNote: 'Food note at order level',
  items: [{ id: 'item-1', name: 'Chicken Burger', quantity: 1, variant: 'Large', addOns: ['Cheese'], specialInstructions: 'NO ONION — EXTRA SPICY' }],
};

describe('KitchenOrderCard', () => {
  afterEach(cleanup);
  it('keeps kitchen-safe item details and special instructions prominent', () => {
    render(<KitchenOrderCard order={kitchenOrder} />);
    expect(screen.getAllByText('SPECIAL INSTRUCTION').length).toBeGreaterThanOrEqual(1);
    expect(screen.getByText('NO ONION — EXTRA SPICY')).toBeTruthy();
    expect(screen.getByText('Variant: Large')).toBeTruthy();
    expect(screen.getByText('+ Cheese')).toBeTruthy();
  });

  it('shows a passive fulfillment-aware Ready state without a handoff action', () => {
    render(<KitchenOrderCard order={kitchenOrder} />);
    expect(screen.getByText('Waiting for service')).toBeTruthy();
    expect(screen.queryByText(/Served|Picked Up|Handed to Rider|Dispatch order/i)).toBeNull();
  });
});
