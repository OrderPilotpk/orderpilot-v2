// @vitest-environment happy-dom
import { cleanup, fireEvent, render, screen } from '@testing-library/react';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { KitchenOrderCard } from '../features/kitchen/KitchenOrderCard';
import { computeAllDayItems } from '../features/kitchen/kitchenPrepState';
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
    expect(screen.getAllByText('Special instruction').length).toBeGreaterThanOrEqual(1);
    expect(screen.getByText('NO ONION — EXTRA SPICY')).toBeTruthy();
    expect(screen.getByText('Variant: Large')).toBeTruthy();
    expect(screen.getByText('+ Cheese')).toBeTruthy();
  });

  it('shows a passive fulfillment-aware Ready state without a handoff action', () => {
    render(<KitchenOrderCard order={kitchenOrder} />);
    expect(screen.getByText('Waiting for service')).toBeTruthy();
    expect(screen.queryByText(/Served|Picked Up|Handed to Rider|Dispatch order/i)).toBeNull();
  });

  it('supports per-item prep checkboxes on active tickets and updates progress', () => {
    const onToggleItem = vi.fn();
    const activeTicket: KitchenOrder = {
      ...kitchenOrder,
      status: 'preparing',
      items: [
        { id: 'item-1', name: 'Chicken Burger', quantity: 2 },
        { id: 'item-2', name: 'Fries', quantity: 1 },
      ],
    };

    const { rerender } = render(
      <KitchenOrderCard order={activeTicket} checkedItemIds={[]} onToggleItem={onToggleItem} />,
    );

    const checkbox = screen.getByRole('checkbox', { name: 'Mark Chicken Burger prepared' });
    fireEvent.click(checkbox);
    expect(onToggleItem).toHaveBeenCalledWith('order-1', 'item-1');

    rerender(
      <KitchenOrderCard order={activeTicket} checkedItemIds={['item-1']} onToggleItem={onToggleItem} />,
    );
    expect(screen.getByText(/1\/2 prepped/)).toBeTruthy();
    expect(screen.getByText('Chicken Burger').className).toContain('line-through');
  });

  it('computes all-day remaining counts excluding checked items and ready tickets', () => {
    const orders: KitchenOrder[] = [
      { ...kitchenOrder, id: 'o1', status: 'confirmed', items: [{ id: 'i1', name: 'Zinger Burger', quantity: 2 }] },
      { ...kitchenOrder, id: 'o2', status: 'preparing', items: [{ id: 'i2', name: 'Zinger Burger', quantity: 3 }] },
      { ...kitchenOrder, id: 'o3', status: 'ready', items: [{ id: 'i3', name: 'Zinger Burger', quantity: 5 }] },
    ];
    const summary = computeAllDayItems(orders, { o1: ['i1'] });
    expect(summary).toEqual([
      { key: 'zinger burger::', name: 'Zinger Burger', variant: null, remaining: 3, total: 5 },
    ]);
  });
});
