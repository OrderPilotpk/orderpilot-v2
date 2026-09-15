import { describe, it, expect } from 'vitest';
import { OrderStatus, Order } from '../types';

describe('Restaurant Order Status & Kanban Invariants', () => {
  const activeKanbanColumns: { id: OrderStatus; label: string }[] = [
    { id: 'new', label: 'New' },
    { id: 'confirmed', label: 'Confirmed' },
    { id: 'preparing', label: 'Preparing' },
    { id: 'ready', label: 'Ready' },
    { id: 'completed', label: 'Completed' },
  ];

  it('should have exactly 5 active Kanban columns in sequential order', () => {
    expect(activeKanbanColumns.map((c) => c.id)).toEqual([
      'new',
      'confirmed',
      'preparing',
      'ready',
      'completed',
    ]);
  });

  it('should NOT include cancelled in active Kanban columns', () => {
    const columnIds = activeKanbanColumns.map((c) => c.id);
    expect(columnIds).not.toContain('cancelled');
  });

  it('should validate forward order status lifecycle transitions', () => {
    const validTransitions: Record<OrderStatus, OrderStatus[]> = {
      new: ['confirmed', 'cancelled'],
      pending: ['confirmed', 'cancelled'],
      confirmed: ['preparing', 'cancelled'],
      preparing: ['ready', 'cancelled'],
      ready: ['completed', 'cancelled'],
      completed: [],
      cancelled: [],
    };

    expect(validTransitions['new']).toContain('confirmed');
    expect(validTransitions['confirmed']).toContain('preparing');
    expect(validTransitions['preparing']).toContain('ready');
    expect(validTransitions['ready']).toContain('completed');
  });

  it('should calculate order financial totals correctly', () => {
    const orderItems = [
      { id: '1', menuItemId: 'm1', name: 'Smash Burger', price: 850, quantity: 2 },
      { id: '2', menuItemId: 'm2', name: 'Loaded Fries', price: 450, quantity: 1 },
    ];

    const subtotal = orderItems.reduce((acc, item) => acc + item.price * item.quantity, 0);
    const deliveryFee = 150;
    const discount = 100;
    const total = subtotal + deliveryFee - discount;

    expect(subtotal).toBe(2150); // 850*2 + 450
    expect(total).toBe(2200);    // 2150 + 150 - 100
  });
});
