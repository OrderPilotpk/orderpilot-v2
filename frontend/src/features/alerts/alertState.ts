import type { Order } from '../../types';

/**
 * What the owner has to act on right now, worked out from the current server state (not from "what
 * changed since the last poll"). A new order stays an alert until its status changes, however many times
 * the page is reloaded, and nothing can be missed because an earlier poll came back empty.
 */
export type AlertKind = 'payment' | 'order' | 'chat';

export interface OrderAlert {
  key: string;
  kind: 'order' | 'payment';
  order: Order;
}

export interface ChatAlert {
  key: string;
  kind: 'chat';
  conversationId: string;
  customerName: string;
}

export type AlertItem = OrderAlert | ChatAlert;

/** Highest first: a payment to verify beats a new order, which beats a customer waiting for staff. */
export const ALERT_PRIORITY: AlertKind[] = ['payment', 'order', 'chat'];

export function needsStaff(conversation: any): boolean {
  return Boolean(
    conversation &&
      (conversation.mode === 'human' ||
        conversation.requiresHuman ||
        conversation.human_takeover === true ||
        conversation.isTakeoverActive === true ||
        conversation.aiStatus === 'needs_attention')
  );
}

function chatName(conversation: any): string {
  return (
    conversation.customerName ||
    conversation.customer?.name ||
    conversation.name ||
    conversation.customerPhone ||
    conversation.phone ||
    'A customer'
  );
}

/**
 * - an order is an alert while it is new and not still waiting for the customer's receipt;
 * - a payment is an alert while its receipt is waiting for verification (and the order is not cancelled);
 * - a chat is an alert while it needs staff and the owner has not dismissed it.
 */
export function deriveAlerts(orders: Order[], conversations: any[], dismissedChatIds: ReadonlySet<string>): AlertItem[] {
  const alerts: AlertItem[] = [];

  for (const order of orders) {
    if (order.status === 'cancelled' || order.status === 'completed') continue;
    if (order.paymentStatus === 'verification_pending') {
      alerts.push({ key: `payment:${order.id}`, kind: 'payment', order });
    } else if (order.status === 'new' && order.paymentStatus !== 'awaiting_receipt') {
      alerts.push({ key: `order:${order.id}`, kind: 'order', order });
    }
  }

  for (const conversation of conversations) {
    if (needsStaff(conversation) && !dismissedChatIds.has(String(conversation.id))) {
      alerts.push({ key: `chat:${conversation.id}`, kind: 'chat', conversationId: String(conversation.id), customerName: chatName(conversation) });
    }
  }

  const rank = (a: AlertItem) => ALERT_PRIORITY.indexOf(a.kind);

  return alerts.sort((a, b) => rank(a) - rank(b));
}

/**
 * What to say after the chime when one new dine-in order has just arrived: which table it is for, so the owner knows
 * without looking. Every other alert keeps the standard phrase of its kind (returns undefined).
 */
export function alertPhrase(fresh: AlertItem[]): string | undefined {
  if (fresh.length !== 1 || fresh[0].kind !== 'order') return undefined;
  const order = fresh[0].order;
  if (order.fulfillmentType !== 'dine_in' && !order.tableNumber) return undefined;

  // "05" is read out as "5".
  const table = String(order.tableNumber ?? '').trim().replace(/^0+(?=\d)/, '');

  return table ? `New dine-in order for table ${table}!` : 'New dine-in order!';
}

/** The kind of sound to play: that of the most important alert. */
export function loudestKind(alerts: AlertItem[]): AlertKind | null {
  for (const kind of ALERT_PRIORITY) {
    if (alerts.some((a) => a.kind === kind)) return kind;
  }

  return null;
}
