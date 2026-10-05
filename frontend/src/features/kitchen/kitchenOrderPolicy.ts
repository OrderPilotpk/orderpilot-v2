import { Order, OrderStatus } from '../../types';
import { isPaymentHold, isTerminalStatus } from '../orders/orderActionPolicy';

export type KitchenLaneKey = 'new' | 'to_prepare' | 'preparing' | 'ready';

export interface KitchenLaneConfig {
  key: KitchenLaneKey;
  label: string;
  statuses: OrderStatus[];
  color: string;
  badgeBg: string;
  badgeText: string;
}

export const KITCHEN_LANES: KitchenLaneConfig[] = [
  {
    key: 'new',
    label: 'New',
    statuses: ['new', 'pending'],
    color: 'border-blue-500',
    badgeBg: 'bg-blue-50 border-blue-200/80',
    badgeText: 'text-blue-700',
  },
  {
    key: 'to_prepare',
    label: 'To Prepare',
    statuses: ['confirmed'],
    color: 'border-amber-500',
    badgeBg: 'bg-amber-50 border-amber-200/80',
    badgeText: 'text-amber-700',
  },
  {
    key: 'preparing',
    label: 'Preparing',
    statuses: ['preparing'],
    color: 'border-purple-500',
    badgeBg: 'bg-purple-50 border-purple-200/80',
    badgeText: 'text-purple-700',
  },
  {
    key: 'ready',
    label: 'Ready',
    statuses: ['ready'],
    color: 'border-emerald-500',
    badgeBg: 'bg-emerald-50 border-emerald-200/80',
    badgeText: 'text-emerald-700',
  },
];

/**
 * Determines whether an order should be visible on the Kitchen board foundation.
 *
 * Rules:
 * - Exclude terminal orders (`completed`, `cancelled`).
 * - Exclude payment-held manual-online orders (`awaiting_receipt`, `verification_pending`, `rejected`).
 * - Dine-In Pay-at-Table with `payment_status=pending` must remain visible.
 */
export function isKitchenVisibleOrder(order: Partial<Order>): boolean {
  if (!order || !order.status) {
    return false;
  }

  // 1. Exclude completed and cancelled terminal orders
  if (isTerminalStatus(order.status)) {
    return false;
  }

  // 2. Exclude payment-held manual-online orders
  // isPaymentHold allows Dine-In cash/Pay-at-Table with pending payment status
  if (isPaymentHold(order)) {
    return false;
  }

  // 3. Must match active kitchen lifecycle stages
  return ['new', 'pending', 'confirmed', 'preparing', 'ready'].includes(order.status);
}

/**
 * Maps an order to its kitchen lane key, or null if excluded.
 */
export function getKitchenLane(order: Partial<Order>): KitchenLaneKey | null {
  if (!isKitchenVisibleOrder(order)) {
    return null;
  }

  switch (order.status) {
    case 'new':
    case 'pending':
      return 'new';
    case 'confirmed':
      return 'to_prepare';
    case 'preparing':
      return 'preparing';
    case 'ready':
      return 'ready';
    default:
      return null;
  }
}

/**
 * Groups orders into the 4 kitchen lanes.
 */
export function groupKitchenOrders(orders: Order[]): Record<KitchenLaneKey, Order[]> {
  const lanes: Record<KitchenLaneKey, Order[]> = {
    new: [],
    to_prepare: [],
    preparing: [],
    ready: [],
  };

  for (const order of orders) {
    const lane = getKitchenLane(order);
    if (lane) {
      lanes[lane].push(order);
    }
  }

  return lanes;
}
