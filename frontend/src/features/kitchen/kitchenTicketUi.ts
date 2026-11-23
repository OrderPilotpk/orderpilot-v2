/**
 * Shared, display-only helpers for kitchen tickets (the Kitchen page and the kitchen display). Nothing here changes an
 * order: it only decides how old a ticket looks and which single next action a ticket offers.
 */

export type TicketAgeTone = 'calm' | 'warning' | 'danger';

/** Minutes since the order was placed (never negative). */
export function ticketAgeMinutes(placedAt: string | null | undefined, now: number = Date.now()): number {
  if (!placedAt) return 0;
  const placed = new Date(placedAt).getTime();
  if (Number.isNaN(placed)) return 0;
  return Math.max(0, Math.floor((now - placed) / 60000));
}

/** Plain age text: "Just in", "7 min", "1 h 05 min". */
export function ticketAgeLabel(minutes: number): string {
  if (minutes < 1) return 'Just in';
  if (minutes < 60) return `${minutes} min`;
  const h = Math.floor(minutes / 60);
  return `${h} h ${String(minutes % 60).padStart(2, '0')} min`;
}

/**
 * How urgent a ticket that is still being worked on looks. Display only: under 10 minutes is calm, 10 to 19 is waiting
 * too long, 20 or more is late. Ready tickets are never shown as late (the kitchen is done with them).
 */
export function ticketAgeTone(minutes: number, status: string): TicketAgeTone {
  if (status === 'ready') return 'calm';
  if (minutes >= 20) return 'danger';
  if (minutes >= 10) return 'warning';
  return 'calm';
}

export const AGE_TONE_TEXT: Record<TicketAgeTone, string> = {
  calm: 'text-ink-muted',
  warning: 'text-warning',
  danger: 'text-danger',
};

export const AGE_TONE_EDGE: Record<TicketAgeTone, string> = {
  calm: 'border-l-line-strong',
  warning: 'border-l-warning',
  danger: 'border-l-danger',
};

export const AGE_TONE_WORD: Record<TicketAgeTone, string> = {
  calm: '',
  warning: 'Waiting long',
  danger: 'Late',
};

/** The one next step a ticket offers in the kitchen, or null when the kitchen is done with it. */
export function ticketNextAction(status: string): { label: string; target: 'preparing' | 'ready' } | null {
  if (status === 'confirmed') return { label: 'Start preparing', target: 'preparing' };
  if (status === 'preparing') return { label: 'Mark ready', target: 'ready' };
  return null;
}

export function fulfillmentLabel(type: string | null | undefined, tableNumber?: string | null): string {
  if (type === 'dine_in') return `Table ${tableNumber || 'not set'}`;
  if (type === 'pickup') return 'Pick-up';
  return 'Delivery';
}
