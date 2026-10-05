import { describe, it, expect } from 'vitest';
import {
  getKitchenLane,
  isKitchenVisibleOrder,
  isKitchenDraggable,
  validateKitchenTransition,
  groupKitchenOrders,
  ALLOWED_KITCHEN_TRANSITIONS,
} from '../features/kitchen/kitchenOrderPolicy';
import { Order } from '../types';

const baseOrder: Order = {
  id: 'order-1',
  orderNumber: '#ORD-001',
  customerId: 'cust-1',
  customerName: 'Ali Khan',
  customerPhone: '03001234567',
  deliveryAddress: 'House 1',
  area: 'Gulberg',
  status: 'new',
  items: [
    {
      id: 'item-1',
      menuItemId: 'menu-1',
      name: 'Chicken Karahi',
      price: 1500,
      quantity: 1,
    },
  ],
  subtotal: 1500,
  deliveryFee: 100,
  discount: 0,
  total: 1600,
  paymentMethod: 'cod',
  paymentStatus: 'pending',
  createdAt: '2026-10-05T10:00:00Z',
  updatedAt: '2026-10-05T10:00:00Z',
  source: 'whatsapp',
  fulfillmentType: 'delivery',
};

describe('Kitchen Order Policy & Drag/Drop Transition Rules', () => {
  describe('Lane Mapping & Visibility', () => {
    it('maps new and pending to "new" lane', () => {
      expect(getKitchenLane({ ...baseOrder, status: 'new' })).toBe('new');
      expect(getKitchenLane({ ...baseOrder, status: 'pending' })).toBe('new');
    });

    it('maps confirmed to "to_prepare" lane', () => {
      expect(getKitchenLane({ ...baseOrder, status: 'confirmed' })).toBe('to_prepare');
    });

    it('maps preparing to "preparing" lane', () => {
      expect(getKitchenLane({ ...baseOrder, status: 'preparing' })).toBe('preparing');
    });

    it('maps ready to "ready" lane', () => {
      expect(getKitchenLane({ ...baseOrder, status: 'ready' })).toBe('ready');
    });

    it('excludes terminal orders (completed and cancelled)', () => {
      expect(isKitchenVisibleOrder({ ...baseOrder, status: 'completed' })).toBe(false);
      expect(isKitchenVisibleOrder({ ...baseOrder, status: 'cancelled' })).toBe(false);
    });

    it('excludes payment-held manual online orders', () => {
      const heldStatuses: Order['paymentStatus'][] = [
        'awaiting_receipt',
        'verification_pending',
        'rejected',
      ];
      for (const paymentStatus of heldStatuses) {
        const order: Order = {
          ...baseOrder,
          status: 'new',
          paymentMethod: 'bank_transfer',
          paymentStatus,
        };
        expect(isKitchenVisibleOrder(order)).toBe(false);
        expect(getKitchenLane(order)).toBeNull();
      }
    });

    it('keeps Dine-In Pay-at-Table pending orders visible', () => {
      const order: Order = {
        ...baseOrder,
        fulfillmentType: 'dine_in',
        tableNumber: 'Table 3',
        paymentMethod: 'cash',
        paymentStatus: 'pending',
        status: 'new',
      };
      expect(isKitchenVisibleOrder(order)).toBe(true);
      expect(getKitchenLane(order)).toBe('new');
    });
  });

  describe('Allowed Forward Next-Step Transitions', () => {
    it('allows New -> To Prepare with confirmation required', () => {
      const order: Order = { ...baseOrder, status: 'new' };
      const validation = validateKitchenTransition(order, 'to_prepare', 'owner');
      expect(validation.allowed).toBe(true);
      expect(validation.requiresConfirmationModal).toBe(true);
      expect(validation.targetStatus).toBe('confirmed');
    });

    it('allows Pending -> To Prepare with confirmation required', () => {
      const order: Order = { ...baseOrder, status: 'pending' };
      const validation = validateKitchenTransition(order, 'to_prepare', 'owner');
      expect(validation.allowed).toBe(true);
      expect(validation.requiresConfirmationModal).toBe(true);
      expect(validation.targetStatus).toBe('confirmed');
    });

    it('allows To Prepare -> Preparing directly without confirmation modal', () => {
      const order: Order = { ...baseOrder, status: 'confirmed' };
      const validation = validateKitchenTransition(order, 'preparing', 'owner');
      expect(validation.allowed).toBe(true);
      expect(validation.requiresConfirmationModal).toBe(false);
      expect(validation.targetStatus).toBe('preparing');
    });

    it('allows Preparing -> Ready directly without confirmation modal', () => {
      const order: Order = { ...baseOrder, status: 'preparing' };
      const validation = validateKitchenTransition(order, 'ready', 'owner');
      expect(validation.allowed).toBe(true);
      expect(validation.requiresConfirmationModal).toBe(false);
      expect(validation.targetStatus).toBe('ready');
    });
  });

  describe('Skipped Transitions Rejected', () => {
    it('rejects New -> Preparing (skipping To Prepare)', () => {
      const order: Order = { ...baseOrder, status: 'new' };
      const validation = validateKitchenTransition(order, 'preparing', 'owner');
      expect(validation.allowed).toBe(false);
    });

    it('rejects New -> Ready (skipping To Prepare & Preparing)', () => {
      const order: Order = { ...baseOrder, status: 'new' };
      const validation = validateKitchenTransition(order, 'ready', 'owner');
      expect(validation.allowed).toBe(false);
    });

    it('rejects To Prepare -> Ready (skipping Preparing)', () => {
      const order: Order = { ...baseOrder, status: 'confirmed' };
      const validation = validateKitchenTransition(order, 'ready', 'owner');
      expect(validation.allowed).toBe(false);
    });
  });

  describe('Backward Transitions Rejected', () => {
    it('rejects To Prepare -> New', () => {
      const order: Order = { ...baseOrder, status: 'confirmed' };
      const validation = validateKitchenTransition(order, 'new', 'owner');
      expect(validation.allowed).toBe(false);
    });

    it('rejects Preparing -> To Prepare', () => {
      const order: Order = { ...baseOrder, status: 'preparing' };
      const validation = validateKitchenTransition(order, 'to_prepare', 'owner');
      expect(validation.allowed).toBe(false);
    });

    it('rejects Preparing -> New', () => {
      const order: Order = { ...baseOrder, status: 'preparing' };
      const validation = validateKitchenTransition(order, 'new', 'owner');
      expect(validation.allowed).toBe(false);
    });

    it('rejects Ready -> Preparing', () => {
      const order: Order = { ...baseOrder, status: 'ready' };
      const validation = validateKitchenTransition(order, 'preparing', 'owner');
      expect(validation.allowed).toBe(false);
    });

    it('rejects Ready -> To Prepare', () => {
      const order: Order = { ...baseOrder, status: 'ready' };
      const validation = validateKitchenTransition(order, 'to_prepare', 'owner');
      expect(validation.allowed).toBe(false);
    });

    it('rejects Ready -> New', () => {
      const order: Order = { ...baseOrder, status: 'ready' };
      const validation = validateKitchenTransition(order, 'new', 'owner');
      expect(validation.allowed).toBe(false);
    });
  });

  describe('Ready is Read-Only & Has No Forward Transition', () => {
    it('defines no allowed kitchen transitions for ready lane', () => {
      expect(ALLOWED_KITCHEN_TRANSITIONS.ready).toEqual([]);
    });

    it('marks ready cards as non-draggable', () => {
      const order: Order = { ...baseOrder, status: 'ready' };
      expect(isKitchenDraggable(order)).toBe(false);
    });

    it('allows new, confirmed, and preparing cards to be dragged', () => {
      expect(isKitchenDraggable({ ...baseOrder, status: 'new' })).toBe(true);
      expect(isKitchenDraggable({ ...baseOrder, status: 'pending' })).toBe(true);
      expect(isKitchenDraggable({ ...baseOrder, status: 'confirmed' })).toBe(true);
      expect(isKitchenDraggable({ ...baseOrder, status: 'preparing' })).toBe(true);
    });
  });

  describe('groupKitchenOrders', () => {
    it('correctly partitions a mix of orders into lanes', () => {
      const orders: Order[] = [
        { ...baseOrder, id: '1', status: 'new' },
        { ...baseOrder, id: '2', status: 'confirmed' },
        { ...baseOrder, id: '3', status: 'preparing' },
        { ...baseOrder, id: '4', status: 'ready' },
        { ...baseOrder, id: '5', status: 'completed' }, // excluded
      ];
      const lanes = groupKitchenOrders(orders);
      expect(lanes.new.map((o) => o.id)).toEqual(['1']);
      expect(lanes.to_prepare.map((o) => o.id)).toEqual(['2']);
      expect(lanes.preparing.map((o) => o.id)).toEqual(['3']);
      expect(lanes.ready.map((o) => o.id)).toEqual(['4']);
    });
  });
});
