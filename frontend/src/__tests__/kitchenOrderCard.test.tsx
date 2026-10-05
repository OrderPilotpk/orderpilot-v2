// @vitest-environment happy-dom

import { render, screen, fireEvent } from '@testing-library/react';
import { describe, expect, it, vi } from 'vitest';
import { KitchenOrderCard } from '../features/kitchen/KitchenOrderCard';
import { KitchenOrder } from '../api/kitchen.api';

const kitchenOrder: KitchenOrder = {
  id: 'order-1',
  orderNumber: '#OP-001',
  status: 'new',
  fulfillmentType: 'dine_in',
  tableNumber: '07',
  source: 'qr_menu',
  placedAt: '2026-10-05T10:00:00Z',
  createdAt: '2026-10-05T10:00:00Z',
  kitchenHandedOffAt: null,
  orderNote: 'Food note at order level',
  items: [{
    id: 'item-1',
    name: 'Chicken Burger',
    quantity: 1,
    specialInstructions: 'NO ONION — EXTRA SPICY',
  }],
};

describe('KitchenOrderCard', () => {
  it('renders item instructions in a prominent warning block', () => {
    render(<KitchenOrderCard order={kitchenOrder} />);

    expect(screen.getAllByText('SPECIAL INSTRUCTION').length).toBeGreaterThanOrEqual(1);
    expect(screen.getByText('NO ONION — EXTRA SPICY')).toBeTruthy();
    expect(screen.getByText('#OP-001')).toBeTruthy();
    expect(screen.getByText('Table 07')).toBeTruthy();
  });

  it('renders handoff action button for ready orders', () => {
    const onHandoff = vi.fn();
    const readyOrder: KitchenOrder = {
      ...kitchenOrder,
      status: 'ready',
    };

    render(<KitchenOrderCard order={readyOrder} onHandoff={onHandoff} />);

    const button = screen.getByRole('button', { name: 'Served' });
    expect(button).toBeTruthy();

    fireEvent.click(button);
    expect(onHandoff).toHaveBeenCalledWith(readyOrder);
  });
});
