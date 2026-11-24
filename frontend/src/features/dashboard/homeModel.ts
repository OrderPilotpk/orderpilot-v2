import type { Order } from '../../types';
import { deriveAlerts } from '../alerts/alertState';

/** One thing on the Home action list. `to` is a route; the row's button says what pressing it does. */
export interface HomeAction {
  id: 'payments' | 'orders' | 'chats' | 'whatsapp';
  label: string;
  detail: string;
  to: string;
  cta: string;
  tone: 'warning' | 'danger';
}

const plural = (n: number, one: string, many: string) => `${n} ${n === 1 ? one : many}`;

/**
 * What the owner has to do right now, from the same server state the alert strip uses (deriveAlerts), plus the WhatsApp
 * connection. Only real items appear: nothing is listed with a count of zero, and an empty list means there is nothing to do.
 */
export function buildHomeActions(orders: Order[], conversations: unknown[], whatsappConnected: boolean): HomeAction[] {
  const alerts = deriveAlerts(orders, conversations as any[], new Set());
  const payments = alerts.filter((a) => a.kind === 'payment').length;
  const fresh = alerts.filter((a) => a.kind === 'order').length;
  const chats = alerts.filter((a) => a.kind === 'chat').length;
  const actions: HomeAction[] = [];

  if (!whatsappConnected) {
    actions.push({
      id: 'whatsapp', tone: 'danger', label: 'WhatsApp is disconnected',
      detail: 'Customers cannot message you or order on WhatsApp until it is reconnected.', to: '/settings?tab=whatsapp', cta: 'Reconnect',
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
      detail: 'The assistant handed these chats to you.', to: '/inbox', cta: 'Open inbox',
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
