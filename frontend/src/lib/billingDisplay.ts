import type { BillingSummary, BillingSummaryEntitlement, CommercialAccessSnapshot } from '../features/settings/api/billingSummaryApi';

/**
 * Phase 8: presentation of the PAYG billing snapshot Laravel reports (/billing/summary). Pure functions, no access decisions:
 * every state, deadline and amount comes from the server. Time-based text is computed on the SERVER clock (server_time plus the
 * time elapsed since the answer arrived), so a wrong device clock can never show a trial or a grace period as longer or shorter.
 * Nothing here invents a price, fee, grace length or add-on term.
 */

export type Tone = 'ok' | 'info' | 'warn' | 'danger' | 'neutral';

const MINUTE = 60_000;
const HOUR = 60 * MINUTE;
const DAY = 24 * HOUR;

/** Server clock minus device clock, measured when the snapshot arrived. */
export function clockOffsetMs(serverTimeIso: string | null | undefined, receivedAtMs: number): number {
  const server = serverTimeIso ? Date.parse(serverTimeIso) : NaN;
  return Number.isFinite(server) && receivedAtMs > 0 ? server - receivedAtMs : 0;
}

/** Milliseconds from "now on the server clock" until the deadline (negative once it has passed); null without a deadline. */
export function remainingMs(deadlineIso: string | null | undefined, offsetMs: number, nowMs: number): number | null {
  const deadline = deadlineIso ? Date.parse(deadlineIso) : NaN;
  return Number.isFinite(deadline) ? deadline - (nowMs + offsetMs) : null;
}

/** "2 days 5 hours", "3 hours 12 minutes", "45 minutes", "less than a minute". Rounds down: never promises more time. */
export function formatRemaining(ms: number): string {
  if (ms < MINUTE) return 'less than a minute';
  const days = Math.floor(ms / DAY);
  const hours = Math.floor((ms % DAY) / HOUR);
  const minutes = Math.floor((ms % HOUR) / MINUTE);
  const unit = (n: number, word: string) => `${n} ${word}${n === 1 ? '' : 's'}`;
  if (days > 0) return hours > 0 ? `${unit(days, 'day')} ${unit(hours, 'hour')}` : unit(days, 'day');
  if (hours > 0) return minutes > 0 ? `${unit(hours, 'hour')} ${unit(minutes, 'minute')}` : unit(hours, 'hour');
  return unit(minutes, 'minute');
}

/** A server instant in the restaurant's own time zone (stored in UTC, shown locally — contract T-2). */
export function formatInZone(iso: string | null | undefined, timeZone: string | null | undefined): string {
  if (!iso) return '';
  const date = new Date(iso);
  if (Number.isNaN(date.getTime())) return '';
  const options: Intl.DateTimeFormatOptions = { day: 'numeric', month: 'short', year: 'numeric', hour: 'numeric', minute: '2-digit' };
  try {
    return new Intl.DateTimeFormat('en-PK', { ...options, timeZone: timeZone || 'Asia/Karachi', timeZoneName: 'short' }).format(date);
  } catch {
    return new Intl.DateTimeFormat('en-PK', { ...options, timeZone: 'UTC', timeZoneName: 'short' }).format(date);
  }
}

export interface TrialView {
  kind: 'active' | 'ended' | 'none';
  title: string;
  detail: string;
  /** The server said "active" but its end has passed on the server clock: the snapshot is stale and must be re-read. */
  stale: boolean;
}

export function trialView(summary: BillingSummary, offsetMs: number, nowMs: number): TrialView {
  const { trial, timezone } = summary;
  const end = formatInZone(trial.ends_at, timezone);
  if (trial.state === 'none' || !trial.ends_at) {
    return { kind: 'none', title: 'No free trial', detail: 'This restaurant has no free-trial dates.', stale: false };
  }
  const left = remainingMs(trial.ends_at, offsetMs, nowMs);
  if (trial.state === 'active' && left !== null && left > 0) {
    return {
      kind: 'active',
      title: `Free trial — ${formatRemaining(left)} left`,
      detail: `Your 14-day free trial ends on ${end}. Orders placed before then carry no commission.`,
      stale: false,
    };
  }
  return {
    kind: 'ended',
    title: 'Free trial ended',
    detail: `Your free trial ended on ${end}. Completed WhatsApp AI orders now carry a commission, paid from your wallet.`,
    stale: trial.state === 'active',
  };
}

export interface WalletFigures { balance_minor: number; reserved_minor: number; pending_topups: number }

/**
 * What the wallet's money means right now — above all, that trial-time top-ups are used only after the trial. The figures are
 * the ones displayed next to it (so the note never describes a different moment than the numbers); the trial comes from the
 * summary.
 */
export function walletNote(summary: Pick<BillingSummary, 'trial' | 'timezone'> | null | undefined, wallet: WalletFigures): string | null {
  const notes: string[] = [];
  if (summary?.trial.state === 'active' && summary.trial.ends_at) {
    const end = formatInZone(summary.trial.ends_at, summary.timezone);
    notes.push(`During your free trial nothing is charged. Money you add now stays in your wallet and is used only for commissions on orders placed after your trial ends (${end}).`);
  }
  if (wallet.balance_minor < 0) {
    notes.push('Your balance is below zero after a reversed top-up. New verified top-ups first cover this amount; nothing is charged automatically.');
  }
  if (wallet.reserved_minor > 0) {
    notes.push('Money held for open orders is not available for new orders until those orders are completed or cancelled.');
  }
  if (wallet.pending_topups > 0) {
    notes.push('Top-ups awaiting verification are not part of your balance yet.');
  }
  return notes.length ? notes.join(' ') : null;
}

export interface AiOrdersView {
  tone: Tone;
  title: string;
  detail: string;
  /** Show the top-up action: only when verified funds are what is missing. */
  topUp: boolean;
}

export function aiOrdersView(summary: BillingSummary): AiOrdersView {
  const { new_orders_permitted: permitted, reason_code: reason } = summary.ai_orders;
  if (reason === 'PREPAID_TOP_UP_REQUIRED') {
    return {
      tone: 'warn',
      title: 'New WhatsApp AI orders are paused',
      detail: 'Your available wallet funds do not cover the commission of a new order. Add funds: once a top-up is verified and covers an order, new AI orders resume automatically. Your dashboard, existing orders, inbox and billing stay available.',
      topUp: true,
    };
  }
  if (reason === 'PRICING_UNAVAILABLE') {
    return {
      tone: 'warn',
      title: 'New WhatsApp AI orders are paused',
      detail: 'Your commission terms could not be read. Please contact OrderPilot support — adding funds will not fix this.',
      topUp: false,
    };
  }
  if (permitted) {
    return summary.trial.state === 'active'
      ? { tone: 'ok', title: 'New WhatsApp AI orders are on', detail: 'Orders placed during your free trial carry no commission.', topUp: false }
      : { tone: 'ok', title: 'New WhatsApp AI orders are on', detail: 'Each new order needs its commission available in your wallet when it is placed.', topUp: false };
  }
  return {
    tone: 'neutral',
    title: 'New WhatsApp AI orders are off',
    detail: 'WhatsApp AI is not taking orders for a reason other than your wallet (for example it is switched off in AI settings).',
    topUp: false,
  };
}

export interface AccessView {
  tone: Tone;
  state: 'grace' | 'paused';
  title: string;
  detail: string;
  deadlineIso: string | null;
  channels: Array<{ key: 'table_qr' | 'web'; label: string; open: boolean }>;
  /** The closed channels in a sentence: "table QR and web" (so the text reads "New table QR and web orders are paused"). */
  closedPhrase: string;
}

const CHANNEL_NOUN: Record<'table_qr' | 'web', string> = { table_qr: 'table QR', web: 'web' };

/**
 * The commercial access state, ONLY when the server really applies it. While the lifecycle is off or only observing
 * (`enforced: false`) nothing is restricted, so nothing is shown. A missing snapshot (older backend) also shows nothing.
 */
export function accessView(access: CommercialAccessSnapshot | null | undefined, timeZone: string | null | undefined): AccessView | null {
  if (!access || access.enforced !== true || (access.state !== 'grace' && access.state !== 'paused')) return null;
  const channels: AccessView['channels'] = [
    { key: 'table_qr', label: 'Table QR ordering', open: access.public_ordering?.table_qr !== false },
    { key: 'web', label: 'Web ordering', open: access.public_ordering?.web !== false },
  ];
  const closed = channels.filter((c) => !c.open).map((c) => CHANNEL_NOUN[c.key]);
  const closedPhrase = closed.join(' and ');
  if (access.state === 'grace') {
    const end = formatInZone(access.grace_ends_at, timeZone);
    return {
      tone: 'warn', state: 'grace', deadlineIso: access.grace_ends_at, channels, closedPhrase,
      title: 'Add funds to keep online ordering open',
      detail: access.grace_ends_at
        ? `Your wallet does not cover new orders. If no verified top-up covers them by ${end}, new online orders will pause. Your dashboard, existing orders and billing stay available.`
        : 'Your wallet does not cover new orders. Add funds to keep online ordering open. Your dashboard, existing orders and billing stay available.',
    };
  }
  return {
    tone: 'danger', state: 'paused', deadlineIso: null, channels, closedPhrase,
    title: closed.length ? 'New online orders are paused' : 'Your account needs a top-up',
    detail: `${closed.length ? `New ${closedPhrase} orders are paused until a verified top-up covers new orders. ` : ''}Your dashboard, existing orders, order history and billing stay available, and customers can still see your menu.`,
  };
}

export interface EntitlementRow {
  feature: string;
  name: string;
  label: string;
  tone: Tone;
}

/** Labels for the canonical entitlement states (Phase 6). `paused` adds the paid-but-paused wording (plan §9.1). */
export function entitlementRow(e: BillingSummaryEntitlement, purchasesEnabled: boolean, timeZone: string | null | undefined, paused: boolean): EntitlementRow {
  const base = { feature: e.feature, name: e.name };
  switch (e.state) {
    case 'core':
      return { ...base, label: 'Included', tone: 'ok' };
    case 'trial':
      return { ...base, label: 'Included during your free trial', tone: 'info' };
    case 'paid_addon': {
      const until = e.ends_at ? ` until ${formatInZone(e.ends_at, timeZone)}` : '';
      return paused
        ? { ...base, label: `Paid${until} — top up your wallet to resume order-taking`, tone: 'warn' }
        : { ...base, label: `Paid add-on${until}`, tone: 'ok' };
    }
    case 'not_purchased':
      return { ...base, label: purchasesEnabled ? 'Add-on — not purchased' : 'Add-on — purchases are not open yet', tone: 'neutral' };
    case 'administratively_denied':
      return { ...base, label: 'Turned off by OrderPilot', tone: 'danger' };
    case 'unavailable':
      return { ...base, label: 'Not available yet', tone: 'neutral' };
    default:
      return { ...base, label: e.allowed ? 'Included' : 'Not available', tone: e.allowed ? 'ok' : 'neutral' };
  }
}
