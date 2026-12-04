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
  /**
   * "waiting": the assistant handed the chat over and nobody has answered. "idle": the team took it over and has gone quiet.
   * "reply": the team took it over and the customer has written back (an unread message), so the team must look.
   */
  reason: 'waiting' | 'idle' | 'reply';
  /** Minutes the team has been quiet (idle reminders only). */
  idleMinutes?: number;
}

/** The team took a chat over and said nothing for this long: remind them. */
export const IDLE_REMINDER_MINUTES = 15;
/** ...and after this long the system gives the chat back to the assistant (the server does it; the text here says so). */
export const IDLE_RETURN_MINUTES = 30;

/** What the owner dismissed: a waiting chat by its id, an idle reminder as "idle:" + id, so dismissing one never hides the other. */
export const idleDismissKey = (conversationId: string) => `idle:${conversationId}`;

/** The key that dismisses this chat alert: a waiting chat by its id, a quiet reminder as "idle:" + id, a reply by its own key. */
export const dismissKeyOf = (alert: ChatAlert): string =>
  alert.reason === 'idle' ? idleDismissKey(alert.conversationId) : alert.reason === 'reply' ? alert.key : alert.conversationId;

/** A customer's reply in a chat the team has: one key per message, so the next message alerts again even after a dismissal. */
export const replyAlertKey = (conversation: any) => `chat-reply:${conversation.id}:${conversation.lastMessageAt ?? conversation.unreadCount}`;

/** The team has this chat and the customer wrote something nobody has read yet. */
export function customerReplied(conversation: any): boolean {
  return Boolean(conversation && staffHasChat(conversation) && !needsStaff(conversation) && Number(conversation.unreadCount) > 0);
}

export type AlertItem = OrderAlert | ChatAlert;

/** Highest first: a payment to verify beats a new order, which beats a customer waiting for staff. */
export const ALERT_PRIORITY: AlertKind[] = ['payment', 'order', 'chat'];

export function needsStaff(conversation: any): boolean {
  // Waiting for a person means the assistant gave up or handed over and nobody has answered. A chat the team has already taken over
  // (they are replying) is NOT waiting, even though it is in human mode.
  return Boolean(conversation && (conversation.requiresHuman || conversation.aiStatus === 'needs_attention'));
}

/** The team has taken this chat over: the assistant is silent until they hand it back. */
export function staffHasChat(conversation: any): boolean {
  return Boolean(
    conversation &&
      (conversation.mode === 'human' ||
        conversation.human_takeover === true ||
        conversation.isTakeoverActive === true ||
        conversation.handlingMode === 'human')
  );
}

/** Whole minutes since the team last did something in a chat they took over; null if it is not theirs or the time is unknown. */
export function minutesQuiet(conversation: any, nowMs: number): number | null {
  if (!staffHasChat(conversation) || needsStaff(conversation)) return null;
  const since = conversation.humanLastActivityAt ? new Date(conversation.humanLastActivityAt).getTime() : NaN;
  if (Number.isNaN(since)) return null;

  return Math.max(0, Math.floor((nowMs - since) / 60_000));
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
export function deriveAlerts(orders: Order[], conversations: any[], dismissedChatIds: ReadonlySet<string>, nowMs: number = Date.now()): AlertItem[] {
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
    const id = String(conversation.id);

    if (needsStaff(conversation)) {
      if (!dismissedChatIds.has(id)) {
        alerts.push({ key: `chat:${id}`, kind: 'chat', conversationId: id, customerName: chatName(conversation), reason: 'waiting' });
      }
      continue;
    }

    if (customerReplied(conversation)) {
      const key = replyAlertKey(conversation);
      if (!dismissedChatIds.has(key)) alerts.push({ key, kind: 'chat', conversationId: id, customerName: chatName(conversation), reason: 'reply' });
      continue;
    }

    const quiet = minutesQuiet(conversation, nowMs);
    if (quiet !== null && quiet >= IDLE_REMINDER_MINUTES && !dismissedChatIds.has(idleDismissKey(id))) {
      alerts.push({ key: `chat-idle:${id}`, kind: 'chat', conversationId: id, customerName: chatName(conversation), reason: 'idle', idleMinutes: quiet });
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
