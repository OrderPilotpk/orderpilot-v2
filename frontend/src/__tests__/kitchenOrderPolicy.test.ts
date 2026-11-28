import { describe, expect, it } from 'vitest';
import {
  ALLOWED_KITCHEN_TRANSITIONS,
  KITCHEN_LANES,
  getKitchenLane,
  getKitchenReadyContext,
  groupKitchenOrders,
  isKitchenDraggable,
  isKitchenVisibleOrder,
  validateKitchenTransition,
} from '../features/kitchen/kitchenOrderPolicy';
import { KitchenOrder } from '../api/kitchen.api';

const baseOrder: KitchenOrder = {
  id: 'order-1', orderNumber: '#ORD-001', status: 'confirmed',
  items: [{ id: 'item-1', name: 'Chicken Karahi', quantity: 1 }],
  createdAt: '2026-10-05T10:00:00Z', source: 'whatsapp', fulfillmentType: 'delivery',
};

describe('Kitchen preparation policy', () => {
  it('defines exactly To Prepare, Preparing, and Ready lanes', () => {
    expect(KITCHEN_LANES.map((lane) => lane.label)).toEqual(['To prepare', 'Preparing', 'Ready']);
  });

  it('maps only confirmed, preparing, and ready orders to the kitchen', () => {
    expect(getKitchenLane({ ...baseOrder, status: 'confirmed' })).toBe('to_prepare');
    expect(getKitchenLane({ ...baseOrder, status: 'preparing' })).toBe('preparing');
    expect(getKitchenLane({ ...baseOrder, status: 'ready' })).toBe('ready');
    expect(getKitchenLane({ ...baseOrder, status: 'new' })).toBeNull();
    expect(getKitchenLane({ ...baseOrder, status: 'pending' })).toBeNull();
    expect(isKitchenVisibleOrder({ ...baseOrder, status: 'completed' as any })).toBe(false);
    expect(isKitchenVisibleOrder({ ...baseOrder, status: 'cancelled' as any })).toBe(false);
  });

  it('allows sequential preparation transitions only and leaves Ready terminal', () => {
    expect(validateKitchenTransition({ ...baseOrder, status: 'confirmed' }, 'preparing', 'operator').allowed).toBe(true);
    expect(validateKitchenTransition({ ...baseOrder, status: 'preparing' }, 'ready', 'operator').allowed).toBe(true);
    expect(validateKitchenTransition({ ...baseOrder, status: 'confirmed' }, 'ready', 'operator').allowed).toBe(false);
    expect(validateKitchenTransition({ ...baseOrder, status: 'ready' }, 'preparing', 'operator').allowed).toBe(false);
    expect(ALLOWED_KITCHEN_TRANSITIONS.ready).toEqual([]);
    expect(isKitchenDraggable({ ...baseOrder, status: 'ready' })).toBe(false);
    expect(isKitchenDraggable({ ...baseOrder, status: 'new' })).toBe(false);
  });

  it('partitions only preparation tickets into the three lanes', () => {
    const lanes = groupKitchenOrders([
      { ...baseOrder, id: 'new', status: 'new' },
      { ...baseOrder, id: 'confirmed', status: 'confirmed' },
      { ...baseOrder, id: 'preparing', status: 'preparing' },
      { ...baseOrder, id: 'ready', status: 'ready' },
    ]);
    expect(lanes.to_prepare.map((order) => order.id)).toEqual(['confirmed']);
    expect(lanes.preparing.map((order) => order.id)).toEqual(['preparing']);
    expect(lanes.ready.map((order) => order.id)).toEqual(['ready']);
  });

  it('uses fulfillment-aware passive Ready wording', () => {
    expect(getKitchenReadyContext('dine_in')).toBe('Waiting for service');
    expect(getKitchenReadyContext('pickup')).toBe('Waiting for pickup');
    expect(getKitchenReadyContext('delivery')).toBe('Waiting for dispatch');
  });
});
