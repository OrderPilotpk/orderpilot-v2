import { describe, it, expect } from 'vitest';
import {
  getKitchenLane,
  isKitchenVisibleOrder,
  groupKitchenOrders,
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

describe('Kitchen Order Policy & Lane Mapping Rules', () => {
  describe('Lane Mapping for Active Orders', () => {
    it('maps new status to "new" lane', () => {
      const order: Order = { ...baseOrder, status: 'new' };
      expect(isKitchenVisibleOrder(order)).toBe(true);
      expect(getKitchenLane(order)).toBe('new');
    });

    it('maps pending status to "new" lane', () => {
      const order: Order = { ...baseOrder, status: 'pending' };
      expect(isKitchenVisibleOrder(order)).toBe(true);
      expect(getKitchenLane(order)).toBe('new');
    });

    it('maps confirmed status to "to_prepare" lane', () => {
      const order: Order = { ...baseOrder, status: 'confirmed' };
      expect(isKitchenVisibleOrder(order)).toBe(true);
      expect(getKitchenLane(order)).toBe('to_prepare');
    });

    it('maps preparing status to "preparing" lane', () => {
      const order: Order = { ...baseOrder, status: 'preparing' };
      expect(isKitchenVisibleOrder(order)).toBe(true);
      expect(getKitchenLane(order)).toBe('preparing');
    });

    it('maps ready status to "ready" lane', () => {
      const order: Order = { ...baseOrder, status: 'ready' };
      expect(isKitchenVisibleOrder(order)).toBe(true);
      expect(getKitchenLane(order)).toBe('ready');
    });
  });

  describe('Terminal Status Exclusion', () => {
    it('excludes completed orders from kitchen screen', () => {
      const order: Order = { ...baseOrder, status: 'completed' };
      expect(isKitchenVisibleOrder(order)).toBe(false);
      expect(getKitchenLane(order)).toBeNull();
    });

    it('excludes cancelled orders from kitchen screen', () => {
      const order: Order = { ...baseOrder, status: 'cancelled' };
      expect(isKitchenVisibleOrder(order)).toBe(false);
      expect(getKitchenLane(order)).toBeNull();
    });
  });

  describe('Payment Hold Exclusions for Manual Online Orders', () => {
    it('excludes orders awaiting receipt upload', () => {
      const order: Order = {
        ...baseOrder,
        status: 'new',
        paymentMethod: 'bank_transfer',
        paymentStatus: 'awaiting_receipt',
      };
      expect(isKitchenVisibleOrder(order)).toBe(false);
      expect(getKitchenLane(order)).toBeNull();
    });

    it('excludes orders with payment verification pending', () => {
      const order: Order = {
        ...baseOrder,
        status: 'new',
        paymentMethod: 'jazzcash',
        paymentStatus: 'verification_pending',
      };
      expect(isKitchenVisibleOrder(order)).toBe(false);
      expect(getKitchenLane(order)).toBeNull();
    });

    it('excludes orders with rejected online payment', () => {
      const order: Order = {
        ...baseOrder,
        status: 'new',
        paymentMethod: 'easypaisa',
        paymentStatus: 'rejected',
      };
      expect(isKitchenVisibleOrder(order)).toBe(false);
      expect(getKitchenLane(order)).toBeNull();
    });
  });

  describe('Dine-In Pay-at-Table Rules', () => {
    it('keeps Dine-In Pay-at-Table orders with payment_status=pending visible', () => {
      const dineInOrder: Order = {
        ...baseOrder,
        fulfillmentType: 'dine_in',
        tableNumber: '4',
        paymentMethod: 'cash',
        paymentStatus: 'pending',
        status: 'confirmed',
      };
      expect(isKitchenVisibleOrder(dineInOrder)).toBe(true);
      expect(getKitchenLane(dineInOrder)).toBe('to_prepare');
    });

    it('keeps Dine-In Pay-at-Table orders with payment_method=cod visible across stages', () => {
      const stages: Array<{ status: Order['status']; expectedLane: string }> = [
        { status: 'new', expectedLane: 'new' },
        { status: 'confirmed', expectedLane: 'to_prepare' },
        { status: 'preparing', expectedLane: 'preparing' },
        { status: 'ready', expectedLane: 'ready' },
      ];

      for (const { status, expectedLane } of stages) {
        const order: Order = {
          ...baseOrder,
          fulfillmentType: 'dine_in',
          tableNumber: 'Table 7',
          paymentMethod: 'cod',
          paymentStatus: 'pending',
          status,
        };
        expect(isKitchenVisibleOrder(order)).toBe(true);
        expect(getKitchenLane(order)).toBe(expectedLane);
      }
    });

    it('excludes Dine-In orders if payment status is explicitly rejected', () => {
      const order: Order = {
        ...baseOrder,
        fulfillmentType: 'dine_in',
        tableNumber: 'Table 7',
        paymentMethod: 'cash',
        paymentStatus: 'rejected',
        status: 'new',
      };
      expect(isKitchenVisibleOrder(order)).toBe(false);
      expect(getKitchenLane(order)).toBeNull();
    });
  });

  describe('groupKitchenOrders', () => {
    it('correctly partitions a mix of orders into the 4 lanes and excludes ineligible ones', () => {
      const orders: Order[] = [
        { ...baseOrder, id: '1', orderNumber: '#1', status: 'new' },
        { ...baseOrder, id: '2', orderNumber: '#2', status: 'pending' },
        { ...baseOrder, id: '3', orderNumber: '#3', status: 'confirmed' },
        { ...baseOrder, id: '4', orderNumber: '#4', status: 'preparing' },
        { ...baseOrder, id: '5', orderNumber: '#5', status: 'ready' },
        { ...baseOrder, id: '6', orderNumber: '#6', status: 'completed' }, // excluded
        { ...baseOrder, id: '7', orderNumber: '#7', status: 'cancelled' }, // excluded
        {
          ...baseOrder,
          id: '8',
          orderNumber: '#8',
          status: 'new',
          paymentMethod: 'bank_transfer',
          paymentStatus: 'verification_pending',
        }, // excluded (payment hold)
        {
          ...baseOrder,
          id: '9',
          orderNumber: '#9',
          fulfillmentType: 'dine_in',
          tableNumber: 'Table 2',
          paymentMethod: 'cash',
          paymentStatus: 'pending',
          status: 'confirmed',
        }, // included in to_prepare
      ];

      const grouped = groupKitchenOrders(orders);

      expect(grouped.new.map((o) => o.id)).toEqual(['1', '2']);
      expect(grouped.to_prepare.map((o) => o.id)).toEqual(['3', '9']);
      expect(grouped.preparing.map((o) => o.id)).toEqual(['4']);
      expect(grouped.ready.map((o) => o.id)).toEqual(['5']);
    });
  });
});
