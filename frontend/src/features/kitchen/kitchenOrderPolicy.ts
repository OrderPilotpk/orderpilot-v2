import { OrderStatus } from '../../types';
import { KitchenOrder } from '../../api/kitchen.api';
import {
  canStartPreparing,
  canMarkReady,
  isPaymentHold,
  isTerminalStatus,
} from '../orders/orderActionPolicy';

export type KitchenLaneKey = 'to_prepare' | 'preparing' | 'ready';

export interface KitchenLaneConfig {
  key: KitchenLaneKey;
  label: string;
  statuses: OrderStatus[];
  color: string;
  badgeBg: string;
  badgeText: string;
  description: string;
}

export const KITCHEN_LANES: KitchenLaneConfig[] = [
  {
    key: 'to_prepare',
    label: 'To Prepare',
    statuses: ['confirmed'],
    color: 'border-amber-500',
    badgeBg: 'bg-amber-50 border-amber-200/80',
    badgeText: 'text-amber-700',
    description: 'Confirmed & queued for preparation',
  },
  {
    key: 'preparing',
    label: 'Preparing',
    statuses: ['preparing'],
    color: 'border-purple-500',
    badgeBg: 'bg-purple-50 border-purple-200/80',
    badgeText: 'text-purple-700',
    description: 'Currently in the kitchen / on the line',
  },
  {
    key: 'ready',
    label: 'Ready',
    statuses: ['ready'],
    color: 'border-emerald-500',
    badgeBg: 'bg-emerald-50 border-emerald-200/80',
    badgeText: 'text-emerald-700',
    description: 'Food prepared and waiting for the next operational step',
  },
];

/**
 * Strict kitchen lane transitions:
 * Forward only, single step, no skipping, no backward transitions.
 */
export const ALLOWED_KITCHEN_TRANSITIONS: Record<KitchenLaneKey, KitchenLaneKey[]> = {
  to_prepare: ['preparing'],
  preparing: ['ready'],
  ready: [],
};

export function getKitchenReadyContext(fulfillmentType?: string | null): string {
  switch (fulfillmentType) {
    case 'dine_in':
      return 'Waiting for service';
    case 'pickup':
      return 'Waiting for pickup';
    case 'delivery':
      return 'Waiting for dispatch';
    default:
      return 'Waiting for next step';
  }
}

/**
 * Determines whether an order should be visible on the Kitchen board foundation.
 */
export function isKitchenVisibleOrder(order: Partial<KitchenOrder>): boolean {
  if (!order || !order.status) {
    return false;
  }

  // Exclude completed and cancelled terminal orders
  if (isTerminalStatus(order.status)) {
    return false;
  }

  // Exclude payment-held manual-online orders if payment information is present
  if (isPaymentHold(order as Parameters<typeof isPaymentHold>[0])) {
    return false;
  }

  return ['confirmed', 'preparing', 'ready'].includes(order.status);
}

/**
 * Maps an order to its kitchen lane key, or null if excluded.
 */
export function getKitchenLane(order: Partial<KitchenOrder>): KitchenLaneKey | null {
  if (!isKitchenVisibleOrder(order)) {
    return null;
  }

  switch (order.status) {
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
 * Determines whether an order is allowed to be dragged on the Kitchen board.
 * Only confirmed and preparing tickets can be dragged forward.
 */
export function isKitchenDraggable(order: Partial<KitchenOrder>): boolean {
  if (!order || !order.status) return false;
  if (isTerminalStatus(order.status)) return false;
  const lane = getKitchenLane(order);
  return lane === 'to_prepare' || lane === 'preparing';
}

/**
 * Validates a proposed drag-and-drop transition on the Kitchen board.
 */
export function validateKitchenTransition(
  order: Partial<KitchenOrder>,
  targetLane: KitchenLaneKey,
  role?: string
): {
  allowed: boolean;
  reason?: string;
  requiresConfirmationModal?: boolean;
  targetStatus?: OrderStatus;
} {
  if (!order || !order.status) {
    return { allowed: false, reason: 'Invalid order' };
  }

  if (isTerminalStatus(order.status)) {
    return { allowed: false, reason: 'Terminal orders cannot be moved.' };
  }

  const currentLane = getKitchenLane(order);
  if (!currentLane) {
    return { allowed: false, reason: 'Order is not eligible for kitchen workflow.' };
  }

  if (currentLane === targetLane) {
    return { allowed: false, reason: 'Order is already in this lane.' };
  }

  const allowedTransitions = ALLOWED_KITCHEN_TRANSITIONS[currentLane] || [];
  if (!allowedTransitions.includes(targetLane)) {
    if (currentLane === 'ready') {
      return { allowed: false, reason: 'Ready tickets should be handed off using the action button.' };
    }
    return { allowed: false, reason: `Invalid transition: cannot move order from ${currentLane} to ${targetLane}.` };
  }

  if (targetLane === 'preparing') {
    const check = canStartPreparing(order as Parameters<typeof canStartPreparing>[0], role);
    if (!check.allowed) {
      return { allowed: false, reason: check.reason };
    }
    return {
      allowed: true,
      requiresConfirmationModal: false,
      targetStatus: 'preparing',
    };
  }

  if (targetLane === 'ready') {
    const check = canMarkReady(order as Parameters<typeof canMarkReady>[0], role);
    if (!check.allowed) {
      return { allowed: false, reason: check.reason };
    }
    return {
      allowed: true,
      requiresConfirmationModal: false,
      targetStatus: 'ready',
    };
  }

  return { allowed: false, reason: 'Unsupported transition.' };
}

/**
 * Groups orders into the three preparation lanes.
 */
export function groupKitchenOrders(orders: KitchenOrder[]): Record<KitchenLaneKey, KitchenOrder[]> {
  const lanes: Record<KitchenLaneKey, KitchenOrder[]> = {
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
