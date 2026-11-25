import { Order, OrderStatus } from '../../types';
import { isWebScreenshotOrder } from './orderPresentation';

export type OrderActionKey =
  | 'confirm'
  | 'unconfirm'
  | 'start_preparing'
  | 'mark_ready'
  | 'complete'
  | 'cancel'
  | 'verify_payment'
  | 'reject_payment'
  | 'settle_cash';

export interface OrderActionDefinition {
  key: OrderActionKey;
  label: string;
  variant: 'default' | 'outline' | 'destructive' | 'secondary' | 'success';
  disabled?: boolean;
  disabledReason?: string;
  requiresConfirmationModal?: boolean;
  requiresReasonModal?: boolean;
  requiresPaymentSettlement?: boolean;
}

export function isTerminalStatus(status?: OrderStatus | string | null): boolean {
  return status === 'completed' || status === 'cancelled';
}

export function isDineInCashOrder(order: Partial<Order>): boolean {
  const isDineIn = order.fulfillmentType === 'dine_in' || !!order.tableNumber;
  const isCash = order.paymentMethod === 'cod' || order.paymentMethod === 'cash';
  return isDineIn && isCash;
}

export function isDineInUnpaidCash(order: Partial<Order>): boolean {
  return isDineInCashOrder(order) && order.paymentStatus !== 'paid';
}

export function isPaymentHold(order: Partial<Order>): boolean {
  if (isDineInCashOrder(order)) {
    return order.paymentStatus === 'rejected';
  }
  const heldStatuses = ['awaiting_receipt', 'verification_pending', 'rejected', 'failed'];
  return heldStatuses.includes(order.paymentStatus || '');
}

export function getEffectiveLane(order: Partial<Order>): string {
  if (order.status === 'cancelled') {
    return 'cancelled';
  }
  if (order.status === 'completed') {
    return 'completed';
  }
  if (order.paymentStatus === 'awaiting_receipt') {
    return 'awaiting_receipt';
  }
  if (order.paymentStatus === 'verification_pending') {
    return 'payment_verification';
  }
  if (order.paymentStatus === 'rejected' || order.paymentStatus === 'failed') {
    return 'payment_blocked';
  }
  if (order.status === 'new' || order.status === 'pending') {
    return 'new';
  }
  return order.status || 'new';
}

export function canConfirmOrder(order: Partial<Order>, role?: string): { allowed: boolean; reason?: string } {
  if (isTerminalStatus(order.status)) {
    return { allowed: false, reason: 'Terminal order cannot be confirmed' };
  }
  if (order.status !== 'new' && order.status !== 'pending') {
    return { allowed: false, reason: 'Only new or pending orders can be confirmed' };
  }
  if (isPaymentHold(order)) {
    if (isWebScreenshotOrder(order)) {
      if (order.paymentStatus === 'awaiting_receipt') {
        return { allowed: false, reason: 'Waiting for the customer to send a payment screenshot. You can confirm after you verify it.' };
      }
      if (order.paymentStatus === 'verification_pending') {
        return { allowed: false, reason: 'Check the payment screenshot and press Verify Payment first.' };
      }
      if (order.paymentStatus === 'rejected') {
        return { allowed: false, reason: 'Payment was rejected. Waiting for the customer to send a new screenshot.' };
      }
    }
    if (order.paymentStatus === 'awaiting_receipt') {
      return { allowed: false, reason: 'Payment receipt must be uploaded and verified before confirmation' };
    }
    if (order.paymentStatus === 'verification_pending') {
      return { allowed: false, reason: 'Manual online payment must be verified before confirmation' };
    }
    if (order.paymentStatus === 'rejected') {
      return { allowed: false, reason: 'Cannot confirm order with rejected payment' };
    }
    if (order.paymentStatus === 'failed') {
      return { allowed: false, reason: 'Cannot confirm order with failed payment' };
    }
    return { allowed: false, reason: 'Payment hold must be resolved before confirmation' };
  }
  return { allowed: true };
}

export function canUnconfirmOrder(order: Partial<Order>, role?: string): { allowed: boolean; reason?: string } {
  if (role === 'operator') {
    return { allowed: false, reason: 'Operators cannot undo confirmation' };
  }
  if (order.status !== 'confirmed') {
    return { allowed: false, reason: 'Only confirmed orders can be unconfirmed' };
  }
  if (isTerminalStatus(order.status)) {
    return { allowed: false, reason: 'Terminal order cannot be unconfirmed' };
  }
  if (order.paymentStatus === 'rejected' || order.paymentStatus === 'failed') {
    return { allowed: false, reason: 'Cannot unconfirm order with rejected or failed payment' };
  }
  return { allowed: true };
}

export function canStartPreparing(order: Partial<Order>, role?: string): { allowed: boolean; reason?: string } {
  if (isTerminalStatus(order.status)) {
    return { allowed: false, reason: 'Terminal order cannot be changed' };
  }
  if (order.status !== 'confirmed') {
    return { allowed: false, reason: 'Order must be confirmed before preparation' };
  }
  if (isPaymentHold(order)) {
    return { allowed: false, reason: 'Payment hold must be resolved before starting preparation' };
  }
  return { allowed: true };
}

export function canMarkReady(order: Partial<Order>, role?: string): { allowed: boolean; reason?: string } {
  if (isTerminalStatus(order.status)) {
    return { allowed: false, reason: 'Terminal order cannot be changed' };
  }
  if (order.status !== 'preparing') {
    return { allowed: false, reason: 'Order must be preparing before marking ready' };
  }
  if (isPaymentHold(order)) {
    return { allowed: false, reason: 'Payment hold must be resolved before marking ready' };
  }
  return { allowed: true };
}

export function canCompleteOrder(order: Partial<Order>, role?: string): { allowed: boolean; reason?: string } {
  if (isTerminalStatus(order.status)) {
    return { allowed: false, reason: 'Order is already in a terminal state' };
  }
  if (order.status !== 'ready') {
    return { allowed: false, reason: 'Order must be ready before completing' };
  }
  if (isPaymentHold(order)) {
    return { allowed: false, reason: 'Payment hold must be resolved before completing' };
  }
  // Dine-in cash is settled at table level: serving never waits for the cash.
  return { allowed: true };
}

export function canCancelOrder(order: Partial<Order>, role?: string): { allowed: boolean; reason?: string } {
  if (isTerminalStatus(order.status)) {
    return { allowed: false, reason: 'Terminal orders cannot be cancelled' };
  }
  if (order.paymentStatus === 'paid' && role === 'operator') {
    return { allowed: false, reason: 'Only owners and managers can cancel paid orders' };
  }
  return { allowed: true };
}

export function canVerifyPayment(order: Partial<Order>, role?: string): { allowed: boolean; reason?: string } {
  if (role === 'operator') {
    return { allowed: false, reason: 'Operators cannot verify online payments' };
  }
  if (isTerminalStatus(order.status)) {
    return { allowed: false, reason: 'Cannot verify payment on terminal orders' };
  }
  if (order.paymentStatus !== 'verification_pending') {
    return { allowed: false, reason: 'Payment is not pending verification' };
  }
  return { allowed: true };
}

export function canRejectPayment(order: Partial<Order>, role?: string): { allowed: boolean; reason?: string } {
  if (role === 'operator') {
    return { allowed: false, reason: 'Operators cannot reject payments' };
  }
  if (isTerminalStatus(order.status)) {
    return { allowed: false, reason: 'Cannot reject payment on terminal orders' };
  }
  if (order.paymentStatus !== 'verification_pending') {
    return { allowed: false, reason: 'Payment is not pending verification' };
  }
  return { allowed: true };
}

export function canSettleCash(order: Partial<Order>, role?: string): { allowed: boolean; reason?: string } {
  if (isTerminalStatus(order.status)) {
    return { allowed: false, reason: 'Cannot settle payment on terminal orders' };
  }
  if (order.paymentStatus === 'paid') {
    return { allowed: false, reason: 'Order is already marked as paid' };
  }
  if (!isDineInCashOrder(order)) {
    return { allowed: false, reason: 'Cash settlement only applies to Dine-In cash/COD orders' };
  }
  return { allowed: true };
}

export function getOrderActions(
  order: Partial<Order>,
  userContext: { role?: string } = {}
): {
  primaryAction?: OrderActionDefinition;
  secondaryActions: OrderActionDefinition[];
  dangerActions: OrderActionDefinition[];
} {
  const role = userContext.role || 'owner';
  const secondaryActions: OrderActionDefinition[] = [];
  const dangerActions: OrderActionDefinition[] = [];
  let primaryAction: OrderActionDefinition | undefined;

  // 1. Payment actions if pending verification
  if (order.paymentStatus === 'verification_pending' && !isTerminalStatus(order.status)) {
    const v = canVerifyPayment(order, role);
    primaryAction = {
      key: 'verify_payment',
      label: 'Verify Payment',
      variant: 'default',
      disabled: !v.allowed,
      disabledReason: v.reason,
    };

    const r = canRejectPayment(order, role);
    dangerActions.push({
      key: 'reject_payment',
      label: 'Reject Payment',
      variant: 'destructive',
      disabled: !r.allowed,
      disabledReason: r.reason,
      requiresReasonModal: true,
    });
  } else {
    // Standard Lifecycle Progression
    switch (order.status) {
      case 'new':
      case 'pending': {
        const c = canConfirmOrder(order, role);
        primaryAction = {
          key: 'confirm',
          label: 'Confirm Order',
          variant: 'default',
          disabled: !c.allowed,
          disabledReason: c.reason,
          requiresConfirmationModal: true,
        };
        break;
      }

      case 'confirmed': {
        const p = canStartPreparing(order, role);
        primaryAction = {
          key: 'start_preparing',
          label: 'Start Preparing',
          variant: 'default',
          disabled: !p.allowed,
          disabledReason: p.reason,
        };

        const u = canUnconfirmOrder(order, role);
        secondaryActions.push({
          key: 'unconfirm',
          label: 'Undo Confirmation',
          variant: 'outline',
          disabled: !u.allowed,
          disabledReason: u.reason,
          requiresReasonModal: true,
        });
        break;
      }

      case 'preparing': {
        const r = canMarkReady(order, role);
        primaryAction = {
          key: 'mark_ready',
          label: 'Mark Ready',
          variant: 'default',
          disabled: !r.allowed,
          disabledReason: r.reason,
        };
        break;
      }

      case 'ready': {
        const comp = canCompleteOrder(order, role);
        primaryAction = {
          key: 'complete',
          label: order.fulfillmentType === 'dine_in' || order.tableNumber ? 'Mark Served' : order.fulfillmentType === 'pickup' ? 'Mark Collected' : 'Mark Delivered',
          variant: 'default',
          disabled: !comp.allowed,
          disabledReason: comp.reason,
          requiresConfirmationModal: true,
        };
        if (isDineInUnpaidCash(order)) {
          // Optional: for guests who pay per order. Otherwise payment is collected for the whole table at the end.
          secondaryActions.push({
            key: 'settle_cash',
            label: 'Mark Paid / Cash Collected',
            variant: 'success',
          });
        }
        break;
      }

      case 'completed':
      case 'cancelled':
        // Terminal states - no primary progress action
        break;
    }
  }

  // Settle Cash standalone option if Dine-In unpaid cash in other non-terminal states
  if (
    isDineInUnpaidCash(order) &&
    order.status !== 'ready' &&
    !isTerminalStatus(order.status) &&
    order.paymentStatus !== 'verification_pending'
  ) {
    secondaryActions.push({
      key: 'settle_cash',
      label: 'Collect Cash',
      variant: 'outline',
    });
  }

  // Cancel action
  if (!isTerminalStatus(order.status)) {
    const canc = canCancelOrder(order, role);
    dangerActions.push({
      key: 'cancel',
      label: 'Cancel Order',
      variant: 'destructive',
      disabled: !canc.allowed,
      disabledReason: canc.reason,
      requiresReasonModal: true,
    });
  }

  return { primaryAction, secondaryActions, dangerActions };
}

export type BoardAdvanceKey = 'confirm' | 'start_preparing' | 'mark_ready' | 'complete';

/**
 * The one forward step shown as an arrow on a board card: the next stage of the kitchen flow. Orders that are
 * finished, or held for a payment decision (awaiting receipt, verify, rejected, failed), have no forward step:
 * the payment has to be settled first.
 */
export function nextBoardAction(order: Partial<Order>): { key: BoardAdvanceKey; label: string } | null {
  if (isTerminalStatus(order.status) || isPaymentHold(order)) return null;

  switch (order.status) {
    case 'new':
    case 'pending':
      return { key: 'confirm', label: 'Confirm' };
    case 'confirmed':
      return { key: 'start_preparing', label: 'Start preparing' };
    case 'preparing':
      return { key: 'mark_ready', label: 'Mark ready' };
    case 'ready':
      return {
        key: 'complete',
        label: order.fulfillmentType === 'dine_in' ? 'Mark served' : order.fulfillmentType === 'pickup' ? 'Mark collected' : 'Mark delivered',
      };
    default:
      return null;
  }
}
