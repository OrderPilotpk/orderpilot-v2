import type { BillingSummary, BillingSummaryEntitlement, CommercialAccessSnapshot, CommissionTerms } from '../features/settings/api/billingSummaryApi';
import type { WalletLedgerRow } from '../features/settings/api/walletBillingApi';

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
    detail: `Your free trial ended on ${end}. Completed ${chargesOtherChannels(summary) ? 'orders on the charged channels' : 'WhatsApp AI orders'} now carry a commission, paid from your wallet.`,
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

/** "Dine-in (table QR)" -> "Dine-in": the short channel name used inside sentences. */
const shortChannelLabel = (label: string) => label.replace(/\s*\(.*\)\s*$/, '');

/** "A", "A and B", "A, B and C". */
function joinNames(names: string[]): string {
  if (names.length <= 1) return names.join('');
  return `${names.slice(0, -1).join(', ')} and ${names[names.length - 1]}`;
}

/** The channels the server says carry a commission (empty when it sent no channel list). */
export function chargedChannels(summary: Pick<BillingSummary, 'commission'>) {
  return (summary.commission?.channels ?? []).filter((c) => c.charged);
}

/** True when a channel other than WhatsApp is charged, so wording must not assume WhatsApp is the only charged channel. */
export function chargesOtherChannels(summary: Pick<BillingSummary, 'commission'>): boolean {
  return chargedChannels(summary).some((c) => c.key !== 'whatsapp_ai');
}

export interface AiOrdersView {
  tone: Tone;
  title: string;
  /** What the status row beside the heading says ("Orders are paused"). */
  statusText: string;
  /** The row label: WhatsApp AI orders alone, or orders in general when other channels are charged too. */
  rowLabel: string;
  detail: string;
  /** Show the top-up action: only when verified funds are what is missing. */
  topUp: boolean;
}

export function aiOrdersView(summary: BillingSummary): AiOrdersView {
  const { new_orders_permitted: permitted, reason_code: reason, top_up_resolves: topUpResolves } = summary.ai_orders;
  const multi = chargesOtherChannels(summary);
  const rowLabel = multi ? 'Orders' : 'WhatsApp AI orders';
  if (permitted) {
    const title = multi ? 'New orders are on' : 'New WhatsApp AI orders are on';
    return summary.trial.state === 'active'
      ? { tone: 'ok', title, statusText: 'Orders are on', rowLabel, detail: 'Orders placed during your free trial carry no commission.', topUp: false }
      : { tone: 'ok', title, statusText: 'Orders are on', rowLabel, detail: 'Each new order needs its commission available in your wallet when it is placed.', topUp: false };
  }
  // The top-up action is offered ONLY when the server says insufficient verified funds are the sole blocker.
  if (topUpResolves === true) {
    if (multi) {
      const charged = chargedChannels(summary);
      const paused = charged.filter((c) => !c.open);
      const names = joinNames((paused.length ? paused : charged).map((c) => shortChannelLabel(c.label)));
      return {
        tone: 'warn',
        title: `New orders on ${names} are paused`,
        statusText: 'Orders are paused',
        rowLabel,
        detail: 'Your wallet cannot cover a new order commission. Add money to resume them: once a top-up is verified and covers an order, new orders resume automatically. Your dashboard, existing orders, inbox and billing stay available.',
        topUp: true,
      };
    }
    return {
      tone: 'warn',
      title: 'New WhatsApp AI orders are paused',
      statusText: 'Orders are paused',
      rowLabel,
      detail: 'Your wallet cannot cover a new order commission. Add money to resume new AI orders: once a top-up is verified and covers an order, new AI orders resume automatically. Your dashboard, existing orders, inbox and billing stay available.',
      topUp: true,
    };
  }
  const why: Record<string, string> = {
    PRICING_UNAVAILABLE: 'Your commission terms could not be read. Please contact OrderPilot support — adding money will not fix this.',
    AI_REQUESTED_DISABLED: 'WhatsApp AI is switched off in your AI settings. Turn it on there to take new AI orders.',
    ADMIN_OVERRIDE_DISABLED: 'OrderPilot has turned WhatsApp AI off for your restaurant. Please contact OrderPilot support — adding money will not change this.',
    ACCOUNT_NOT_OPERATIONAL: 'Your account is not active. Please contact OrderPilot support — adding money will not change this.',
  };
  const paused = reason === 'PRICING_UNAVAILABLE';
  return {
    tone: paused ? 'warn' : 'neutral',
    title: paused ? 'New WhatsApp AI orders are paused' : 'New WhatsApp AI orders are off',
    statusText: paused ? 'Orders are paused' : 'Orders are off',
    rowLabel: 'WhatsApp AI orders',
    detail: why[reason] ?? 'WhatsApp AI is not taking new orders for a reason other than your wallet. Please contact OrderPilot support if this is unexpected.',
    topUp: false,
  };
}

export interface WalletBannerView { headline: string; detail: string }

/**
 * The top-of-page wallet banner. When only WhatsApp is charged (or the server sent no channel list) it keeps its original wording.
 * When web and/or dine-in are charged too, it names the paused channels and only says "orders and inbox remain available"; it
 * mentions a channel as still open only when the server reports that channel open.
 */
export function walletBannerView(summary: BillingSummary | null | undefined): WalletBannerView {
  const legacy: WalletBannerView = {
    headline: 'WhatsApp AI is paused — wallet top-up required.',
    detail: 'Your orders, inbox and QR/Web ordering remain available.',
  };
  if (!summary || !chargesOtherChannels(summary)) return legacy;
  const view = aiOrdersView(summary);
  if (!view.topUp) return legacy;
  const charged = chargedChannels(summary);
  const pausedKeys = new Set((charged.filter((c) => !c.open).length ? charged.filter((c) => !c.open) : charged).map((c) => c.key));
  const openNames = (summary.commission?.channels ?? []).filter((c) => c.open && !pausedKeys.has(c.key)).map((c) => shortChannelLabel(c.label));
  return {
    headline: `${view.title} — add funds to your wallet to take orders again.`,
    detail: openNames.length
      ? `Your orders and inbox remain available. New orders on ${joinNames(openNames)} are still open.`
      : 'Your orders and inbox remain available.',
  };
}

// ---- commission ---------------------------------------------------------------------------------------------------

/** Basis points as a percentage, exactly (integer arithmetic): 500 -> "5%", 250 -> "2.5%", 333 -> "3.33%". */
export function formatRate(basisPoints: number): string {
  const bps = Math.max(0, Math.trunc(basisPoints));
  const whole = Math.floor(bps / 100);
  const fraction = String(bps % 100).padStart(2, '0').replace(/0+$/, '');
  return fraction ? `${whole}.${fraction}%` : `${whole}%`;
}

/** What the rate is charged on, from the terms' own components (never assumed). */
export function commissionBasis(terms: CommissionTerms): string {
  const parts = [...terms.eligible_value_components].sort().join('+');
  // The restaurant's discount basis decides the wording: never say "after any discount" for terms charged before discounts.
  const discount = terms.discount_basis === 'before_discount' ? 'before any discount' : 'after any discount';
  if (parts === 'items') return `on the value of the menu items ${discount} (delivery is not charged)`;
  if (parts === 'delivery+items') return `on the value of the items and delivery ${discount}`;
  return 'on the order value set in your terms';
}

/** One sentence per plan §9.1: "You pay 5% on completed orders taken by your WhatsApp AI assistant. AI costs are included." */
export function commissionSentence(terms: CommissionTerms, formatMinor: (minor: number) => string): string {
  const limits: string[] = [];
  if (terms.minimum_fee_minor !== null && terms.minimum_fee_minor > 0) limits.push(`at least ${formatMinor(terms.minimum_fee_minor)}`);
  if (terms.maximum_fee_minor !== null) limits.push(`at most ${formatMinor(terms.maximum_fee_minor)}`);
  const perOrder = limits.length ? ` (${limits.join(' and ')} per order)` : '';
  // With channel data from the server, the channels are stated by the server's own sentence, not assumed to be WhatsApp only.
  if (terms.channels_sentence) return `You pay ${formatRate(terms.rate_basis_points)} ${commissionBasis(terms)}${perOrder}, on completed orders. AI costs are included.`;
  return `You pay ${formatRate(terms.rate_basis_points)} ${commissionBasis(terms)}${perOrder}, on completed orders taken by your WhatsApp AI assistant. AI costs are included.`;
}

/** "December 2026" for the month the server reported, in the restaurant's own time zone. */
export function monthLabel(periodStartIso: string, timeZone: string | null | undefined): string {
  const date = new Date(periodStartIso);
  if (Number.isNaN(date.getTime())) return 'This month';
  try {
    return new Intl.DateTimeFormat('en-PK', { month: 'long', year: 'numeric', timeZone: timeZone || 'Asia/Karachi' }).format(date);
  } catch {
    return new Intl.DateTimeFormat('en-PK', { month: 'long', year: 'numeric', timeZone: 'UTC' }).format(date);
  }
}

// ---- headline -----------------------------------------------------------------------------------------------------

/** The one-line status at the top of the hub (plan §9.1): trial countdown, active, top up to resume, or paused. */
export function headlineStatus(summary: BillingSummary, offsetMs: number, nowMs: number): { label: string; tone: Tone } {
  const access = accessView(summary.commercial_access, summary.timezone);
  if (access?.state === 'paused') return { label: 'Paused — top up to resume online orders', tone: 'danger' };
  const trial = trialView(summary, offsetMs, nowMs);
  if (trial.kind === 'active') {
    const left = remainingMs(summary.trial.ends_at, offsetMs, nowMs) ?? 0;
    return { label: `14-day free trial: ${formatRemaining(left)} left`, tone: 'info' };
  }
  if (summary.ai_orders.top_up_resolves === true || access?.state === 'grace') return { label: 'Top up to resume orders', tone: 'warn' };
  if (!summary.ai_orders.new_orders_permitted) return { label: 'Active — WhatsApp AI orders are off', tone: 'neutral' };
  return { label: 'Active', tone: 'ok' };
}

// ---- ledger rows ----------------------------------------------------------------------------------------------------

export interface LedgerView {
  label: string;
  detail: string | null;
  /** Signed change of the wallet balance (paisa); holds change what is available, not the balance. */
  balanceDelta: number;
  heldDelta: number;
  tone: Tone;
}

/** Plain-language label of one ledger row (never "reservation", "basis points" or "idempotency"). */
export function ledgerView(row: WalletLedgerRow): LedgerView {
  const order = row.order_number ? `Order ${row.order_number}` : null;
  const base = { balanceDelta: row.balance_delta_minor, heldDelta: row.reserved_delta_minor };
  const topUp = row.source_type === 'wallet_topup';
  const addon = row.source_type === 'addon_purchase';
  switch (row.type) {
    case 'credit':
      return { ...base, label: 'Money added', detail: row.reference ? `Reference ${row.reference}` : null, tone: 'ok' };
    case 'debit':
      return addon
        ? { ...base, label: 'Add-on purchased', detail: null, tone: 'neutral' }
        : { ...base, label: 'Commission charged', detail: order, tone: 'neutral' };
    case 'reversal':
      if (topUp) return { ...base, label: 'Top-up reversed', detail: row.reason ?? (row.reference ? `Reference ${row.reference}` : null), tone: 'danger' };
      if (addon) return { ...base, label: 'Add-on refunded', detail: row.reason, tone: 'ok' };
      return { ...base, label: 'Refund', detail: [order, row.reason].filter(Boolean).join(' — ') || null, tone: 'ok' };
    case 'reservation':
      return row.amount_minor === 0
        ? { ...base, label: 'Free-trial order — no commission', detail: order, tone: 'neutral' }
        : { ...base, label: 'Money held for an open order', detail: order, tone: 'neutral' };
    case 'reservation_adjustment':
      return { ...base, label: 'Money held changed', detail: order, tone: 'neutral' };
    case 'release':
      return { ...base, label: 'Money released', detail: order, tone: 'neutral' };
    default:
      return { ...base, label: 'Wallet entry', detail: null, tone: 'neutral' };
  }
}

// ---- WhatsApp usage ---------------------------------------------------------------------------------------------------

/** The server's billing-owner code in plain words. */
export function metaBillsLabel(value: string): string {
  // OrderPilot's own record of who Meta bills. It is a classification, not proof of who owns the Meta account.
  if (value === 'you_directly') return 'Recorded as billed to you (not verified)';
  if (value === 'orderpilot') return 'Recorded as billed to OrderPilot';
  return 'Billing not confirmed yet';
}

/** Meta's own payment-methods page (generic: Meta documents no account-specific link). Payment details are entered only there. */
export const META_BILLING_HUB_URL = 'https://business.facebook.com/latest/billing_hub/payment_methods/';

/** Fraction digits shown for an estimate; anything smaller is written as "< 0.000001", never as zero. */
export const ESTIMATE_MAX_FRACTION_DIGITS = 6;

/**
 * One decimal-string estimate, e.g. "0.160000" -> "0.16", "0.004500" -> "0.0045", "0.0000004" -> "< 0.000001". String math only
 * (no floating point). Digits beyond 6 decimals are cut, which can only make the shown figure slightly LOWER than the estimate,
 * so a nonzero estimate whose first 6 decimals are all zero is shown as "< 0.000001" — a nonzero estimate is never shown as 0.
 * A value that is exactly zero is "0.00". Returns null for a string that is not a plain non-negative decimal.
 */
export function formatEstimateAmount(amount: string): string | null {
  const text = String(amount).trim();
  const match = /^(\d+)(?:\.(\d*))?$/.exec(text);
  if (!match) return null;
  const whole = match[1].replace(/^0+(?=\d)/, '');
  const fraction = (match[2] ?? '').replace(/0+$/, '');
  if (fraction.length <= 2) return `${whole}.${fraction.padEnd(2, '0')}`;
  const kept = fraction.slice(0, ESTIMATE_MAX_FRACTION_DIGITS).replace(/0+$/, '');
  if (whole === '0' && kept === '') return `< 0.${'0'.repeat(ESTIMATE_MAX_FRACTION_DIGITS - 1)}1`;
  return `${whole}.${kept.length < 2 ? kept.padEnd(2, '0') : kept}`;
}

/** Estimates per currency, e.g. {"USD": "0.010000"} -> "USD 0.01"; a tiny one -> "< USD 0.000001". Never a nonzero shown as 0. */
export function formatEstimate(byCurrency: Record<string, string>): string | null {
  const parts = Object.entries(byCurrency).flatMap(([currency, amount]) => {
    const shown = formatEstimateAmount(amount);
    if (shown === null) return [];
    return [shown.startsWith('<') ? `< ${currency} ${shown.slice(2)}` : `${currency} ${shown}`];
  });
  return parts.length ? parts.join(' + ') : null;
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
