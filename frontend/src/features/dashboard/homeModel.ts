import type { Order } from '../../types';
import { IDLE_REMINDER_MINUTES, IDLE_RETURN_MINUTES, deriveAlerts, dismissKeyOf } from '../alerts/alertState';

/** One thing on the Home action list. `to` is a route; the row's button says what pressing it does. */
export interface HomeAction {
  id: 'payments' | 'orders' | 'chats' | 'chat-replies' | 'quiet-chats' | 'whatsapp';
  label: string;
  detail: string;
  to: string;
  cta: string;
  tone: 'warning' | 'danger';
  /** Set on chat rows: Dismiss adds these to the dismissed chat alerts (the same ones the yellow strip uses). */
  dismissKeys?: string[];
}

const plural = (n: number, one: string, many: string) => `${n} ${n === 1 ? one : many}`;

/**
 * What the owner has to do right now, from the same server state the alert strip uses (deriveAlerts), plus the WhatsApp
 * connection. Only real items appear: nothing is listed with a count of zero, and an empty list means there is nothing to do.
 */
export function buildHomeActions(
  orders: Order[],
  conversations: unknown[],
  whatsappConnected: boolean,
  nowMs: number = Date.now(),
  dismissed: ReadonlySet<string> = new Set(),
  /** False when this restaurant has never connected a number: the row asks to connect, not to reconnect. */
  whatsappEverConnected = true
): HomeAction[] {
  const alerts = deriveAlerts(orders, conversations as any[], dismissed, nowMs);
  const keysOf = (reason: 'waiting' | 'reply' | 'idle') =>
    alerts.flatMap((a) => (a.kind === 'chat' && a.reason === reason ? [dismissKeyOf(a)] : []));
  const payments = alerts.filter((a) => a.kind === 'payment').length;
  const fresh = alerts.filter((a) => a.kind === 'order').length;
  const chats = alerts.filter((a) => a.kind === 'chat' && a.reason === 'waiting').length;
  const replies = alerts.filter((a) => a.kind === 'chat' && a.reason === 'reply').length;
  const quiet = alerts.filter((a) => a.kind === 'chat' && a.reason === 'idle');
  const actions: HomeAction[] = [];

  if (!whatsappConnected) {
    actions.push(whatsappEverConnected
      ? {
        id: 'whatsapp', tone: 'danger', label: 'WhatsApp is disconnected',
        detail: 'Customers cannot message you or order on WhatsApp until it is reconnected.', to: '/settings?tab=whatsapp', cta: 'Reconnect',
      }
      : {
        id: 'whatsapp', tone: 'warning', label: 'Connect your WhatsApp number',
        detail: 'Customers can then message you and order on WhatsApp.', to: '/settings?tab=whatsapp', cta: 'Connect',
      });
  }
  if (payments > 0) {
    actions.push({
      id: 'payments', tone: 'warning', label: `${plural(payments, 'payment', 'payments')} to verify`,
      detail: 'The customer sent a receipt. Check it against your account, then verify or reject.', to: '/orders', cta: 'Review payments',
    });
  }
  if (fresh > 0) {
    actions.push({
      id: 'orders', tone: 'warning', label: `${plural(fresh, 'new order', 'new orders')} waiting`,
      detail: 'Confirm an order so the kitchen can start.', to: '/orders', cta: 'Open orders',
    });
  }
  if (chats > 0) {
    actions.push({
      id: 'chats', tone: 'warning', label: `${plural(chats, 'customer is', 'customers are')} waiting for a person`,
      detail: 'The assistant handed these chats to you.', to: '/inbox', cta: 'Open inbox', dismissKeys: keysOf('waiting'),
    });
  }
  if (replies > 0) {
    actions.push({
      id: 'chat-replies', tone: 'warning', label: `${plural(replies, 'customer has', 'customers have')} replied in a chat you took over`,
      detail: 'The assistant stays silent while you have the chat, so only you can answer.', to: '/inbox', cta: 'Open inbox', dismissKeys: keysOf('reply'),
    });
  }
  if (quiet.length > 0) {
    const names = quiet.map((a) => (a.kind === 'chat' ? a.customerName : '')).filter(Boolean);
    actions.push({
      id: 'quiet-chats', tone: 'warning',
      label: quiet.length === 1 ? `${names[0] || 'A customer'}'s chat is still with you` : `${quiet.length} chats are still with you`,
      detail: `You took over and have not replied for ${IDLE_REMINDER_MINUTES} minutes or more. Reply, or hand the chat back to the assistant; after ${IDLE_RETURN_MINUTES} minutes the assistant takes it back by itself.`,
      to: '/inbox', cta: 'Open inbox', dismissKeys: keysOf('idle'),
    });
  }

  return actions;
}

/**
 * "12% more than yesterday" only when the server sent a real, non-zero percentage. A missing value, a flat 0%, and the
 * "new activity" state (yesterday was zero, so there is no percentage to speak of) all say nothing.
 */
export function changeNote(changePct: number | null | undefined, state?: string): string | null {
  if (state === 'new_activity') return null;
  if (typeof changePct !== 'number' || !Number.isFinite(changePct) || changePct === 0) return null;

  return `${Math.abs(Math.round(changePct))}% ${changePct > 0 ? 'more' : 'fewer'} than yesterday`;
}
