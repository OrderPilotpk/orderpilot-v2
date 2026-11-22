import { formatRate, formatInZone } from '../../../../lib/billingDisplay';
import { formatPkrMinor } from '../../../settings/api/walletBillingApi';
import type { AccessDecision, Anomaly, CommissionTerms, IncidentStatus, PaygCohort, PaygRestaurantRow } from '../../api/prepaidAdminApi';

/**
 * Phase 9: wording and tones for the SuperAdmin PAYG screens. Pure functions. Every state shown is one the server reported; the
 * screens never derive a balance, a rate, a deadline or an access decision of their own.
 */
export type Tone = 'ok' | 'info' | 'warn' | 'danger' | 'neutral';

export const TONE_CLASS: Record<Tone, string> = {
  ok: 'border-emerald-300 bg-emerald-50 text-emerald-700',
  info: 'border-sky-300 bg-sky-50 text-sky-700',
  warn: 'border-amber-300 bg-amber-50 text-amber-800',
  danger: 'border-rose-300 bg-rose-50 text-rose-700',
  neutral: 'border-slate-300 bg-slate-100 text-slate-700',
};

export const COHORT_OPTIONS: Array<{ value: PaygCohort; label: string; hint: string }> = [
  { value: 'all', label: 'All PAYG restaurants', hint: 'Every restaurant on pay-as-you-go.' },
  { value: 'trial', label: 'In free trial', hint: 'The 14-day trial has not ended.' },
  { value: 'post_trial', label: 'Trial ended', hint: 'Commission applies to new orders.' },
  { value: 'no_available', label: 'No available funds after trial', hint: 'Balance minus held funds is zero or below.' },
  { value: 'negative', label: 'Negative balance', hint: 'A reversal took the wallet below zero.' },
  { value: 'grace', label: 'Grace (recorded)', hint: 'Only while the access lifecycle is on.' },
  { value: 'paused', label: 'Paused (recorded)', hint: 'Only while the access lifecycle is on.' },
  { value: 'suspended', label: 'Suspended by an administrator', hint: 'Manual suspension.' },
  { value: 'incident', label: 'Unresolved finance incident', hint: 'Open, acknowledged or cleared but not yet resolved.' },
  { value: 'mismatch', label: 'Wallet disagrees with ledger', hint: 'The wallet row differs from its immutable ledger.' },
  { value: 'no_stored_pricing', label: 'No stored pricing version yet', hint: 'Not an error: the platform terms are stored automatically at the first order.' },
  { value: 'pricing_unavailable', label: 'Price cannot be determined', hint: 'Only when the platform terms themselves cannot be resolved.' },
];

export const ANOMALIES: Record<Anomaly, { label: string; tone: Tone; explain: string }> = {
  negative_balance: { label: 'Negative balance', tone: 'danger', explain: 'The wallet is below zero after a reversal. Nothing is charged automatically to recover it; verified top-ups cover it first.' },
  ledger_mismatch: { label: 'Ledger mismatch', tone: 'danger', explain: 'The wallet balance, held funds or active holds differ from the immutable ledger. Investigate before any correction; the ledger is the record.' },
  no_stored_pricing: { label: 'No stored price yet', tone: 'neutral', explain: 'No pricing version is stored for this restaurant yet. It can still be priced: the platform terms are stored automatically at its first order.' },
  pricing_unavailable: { label: 'Price unavailable', tone: 'danger', explain: 'The platform pricing terms cannot be resolved, so this restaurant has no price for new orders. Fix the platform terms in Finance → Setup.' },
  suspended_but_funded: { label: 'Suspended but funded', tone: 'warn', explain: 'The restaurant is suspended while its wallet has available funds. A top-up never lifts a suspension.' },
  outstanding_incident: { label: 'Open incident', tone: 'warn', explain: 'A finance incident has not been cleared or resolved yet.' },
};

export function anomalyInfo(anomaly: string): { label: string; tone: Tone; explain: string } {
  return ANOMALIES[anomaly as Anomaly] ?? { label: anomaly.replace(/_/g, ' '), tone: 'neutral', explain: 'Reported by the server.' };
}

export const INCIDENT_STATUS: Record<IncidentStatus, { label: string; tone: Tone; explain: string }> = {
  open: { label: 'Open', tone: 'danger', explain: 'The wallet is negative and nobody has acknowledged it yet.' },
  acknowledged: { label: 'Acknowledged', tone: 'warn', explain: 'Staff know about it. The wallet is still negative, so the incident stays outstanding.' },
  cleared: { label: 'Cleared', tone: 'info', explain: 'The wallet is back at zero or above. It can now be resolved with a reason.' },
  resolved: { label: 'Resolved', tone: 'ok', explain: 'Closed by a SuperAdmin after the wallet was cleared.' },
};

export function incidentStatusInfo(status: string): { label: string; tone: Tone; explain: string } {
  return INCIDENT_STATUS[status as IncidentStatus] ?? { label: status, tone: 'neutral', explain: '' };
}

/** What the incident's cause says; an unresolved cause is stated, never guessed. */
export function causeLabel(cause: string | null | undefined, transactionId: string | null | undefined): string {
  if (cause === 'identified' && transactionId) return `Ledger entry ${transactionId.slice(0, 8)}`;
  if (cause === 'unresolved') return 'Not identifiable (several balance changes in one second)';
  return '—';
}

export function trialText(trial: { state: string; ends_at: string | null }, timeZone: string | null | undefined): string {
  if (trial.state === 'none' || !trial.ends_at) return 'No trial dates';
  const end = formatInZone(trial.ends_at, timeZone);
  return trial.state === 'active' ? `Trial until ${end}` : `Trial ended ${end}`;
}

/** The commercial access of one row, with the honest reading of an unenforced state. */
export function accessText(access: AccessDecision | null | undefined): { label: string; tone: Tone; note: string | null } {
  if (!access || access.state === 'not_applicable') return { label: 'Not tracked', tone: 'neutral', note: access?.reason_code === 'LIFECYCLE_OFF' ? 'The access lifecycle is off.' : null };
  const labels: Record<string, string> = { healthy: 'Healthy', grace: 'Grace', paused: 'Paused' };
  const tone: Tone = access.state === 'paused' ? 'danger' : access.state === 'grace' ? 'warn' : 'ok';
  return {
    label: labels[access.state] ?? access.state,
    tone,
    note: access.state !== 'healthy' && !access.enforced ? 'Recorded only: nothing is restricted (not enforced).' : null,
  };
}

export function rateText(row: Pick<PaygRestaurantRow, 'commission' | 'trial'>): string {
  const { current_basis_points: current, after_trial_basis_points: after } = row.commission;
  if (row.trial.state === 'active') {
    return `${current === null ? 'unreadable' : formatRate(current)} now, ${after === null ? 'paid rate unreadable' : `${formatRate(after)} after trial`}`;
  }
  return current === null ? 'Unreadable' : formatRate(current);
}

/** One line for a commission terms record: rate, basis, bounds. */
export function termsText(terms: CommissionTerms | null): string {
  if (!terms) return 'Not readable';
  const basis = [...terms.eligible_value_components].sort().join(' + ') || 'unspecified';
  const bounds = [
    terms.minimum_fee_minor !== null ? `min ${formatPkrMinor(terms.minimum_fee_minor)}` : null,
    terms.maximum_fee_minor !== null ? `max ${formatPkrMinor(terms.maximum_fee_minor)}` : 'no per-order cap',
  ].filter(Boolean).join(', ');
  return `${formatRate(terms.rate_basis_points)} on ${basis} (${bounds})`;
}

/** Where a set of commission terms came from, in plain words. Unknown codes are shown as given, never guessed. */
export function termsSourceLabel(source: string | null | undefined): string {
  return ({ payg_trial: 'Free trial terms', payg_global: 'Platform PAYG terms', payg_override: 'Restaurant-specific terms' } as Record<string, string>)[source ?? ''] ?? (source ? source.replace(/_/g, ' ') : 'Source not recorded');
}

/** Effective window of a terms record, exactly as the server reported it. */
export function termsWindow(terms: CommissionTerms | null): string {
  if (!terms) return '';
  const from = terms.effective_from ? `from ${terms.effective_from.slice(0, 10)}` : 'from the start';
  const until = terms.effective_until ? ` until ${terms.effective_until.slice(0, 10)}` : ', no end date';
  return `${from}${until}`;
}

export const LEDGER_TYPE_LABEL: Record<string, string> = {
  credit: 'Top-up credit', debit: 'Charge', reservation: 'Hold', reservation_adjustment: 'Hold changed', release: 'Hold released', reversal: 'Reversal',
};

export function ledgerTypeLabel(type: string, sourceType?: string): string {
  if (type === 'debit') return sourceType === 'addon_purchase' ? 'Add-on charge' : 'Commission charge';
  if (type === 'reversal') return sourceType === 'wallet_topup' ? 'Top-up reversal' : sourceType === 'addon_purchase' ? 'Add-on refund' : 'Commission refund';
  return LEDGER_TYPE_LABEL[type] ?? type;
}

export const ENTITLEMENT_LABEL: Record<string, { label: string; tone: Tone }> = {
  core: { label: 'Included', tone: 'ok' },
  trial: { label: 'Free trial', tone: 'info' },
  paid_addon: { label: 'Paid add-on', tone: 'ok' },
  not_purchased: { label: 'Not purchased', tone: 'neutral' },
  administratively_denied: { label: 'Turned off', tone: 'danger' },
  unavailable: { label: 'Not available yet', tone: 'neutral' },
};

/**
 * Meta billing-owner codes in plain words. These are what a SuperAdmin RECORDED; OrderPilot cannot independently verify who
 * Meta actually bills, so nothing here claims verified direct billing.
 */
export function ownerLabel(owner: string): string {
  return ({ restaurant_direct: 'Recorded as billed to the restaurant', orderpilot: 'Recorded as billed to OrderPilot', unknown: 'Not confirmed' } as Record<string, string>)[owner] ?? owner;
}

/** Decimal-string amounts from the API are shown as given (never parsed to floating point). */
export const shownDecimal = (value: string): string => {
  if (value === '') return '0';
  if (!/^-?\d+\.\d+$/.test(value)) return value;
  // Trailing zeros of a server decimal are noise ("0.000000000000"); keep at least two decimals. String-only, never floating point.
  const [whole, fraction] = value.split('.');
  return `${whole}.${fraction.replace(/0+$/, '').padEnd(2, '0')}`;
};

/** Evidence-coverage status of a WhatsApp usage period, in admin wording. Unknown statuses fail closed (not usable). */
export function waCoverageInfo(status: string): { label: string; tone: Tone; usable: boolean; explain: string } {
  switch (status) {
    case 'complete': return { label: 'Complete evidence', tone: 'ok', usable: true, explain: 'The period has ended and Meta billing evidence covers all of it. Still an estimate, not an invoice.' };
    case 'period_in_progress': return { label: 'Month in progress', tone: 'info', usable: true, explain: 'Observed to date. Later deliveries and status updates will add usage.' };
    case 'before_first_retained_evidence': return { label: 'Partial: before first evidence', tone: 'warn', usable: true, explain: 'The period starts before the oldest retained evidence, so the figures can be low.' };
    case 'out_of_retention': return { label: 'Partial: outside retention', tone: 'warn', usable: true, explain: 'Part of the evidence may have been pruned, so the figures can be low.' };
    case 'no_evidence': return { label: 'No evidence captured yet', tone: 'neutral', usable: false, explain: 'Nothing has been captured, so no usage can be shown. This is not zero usage.' };
    case 'capture_disabled': return { label: 'Capture is off', tone: 'danger', usable: false, explain: 'Meta billing capture is disabled, so usage cannot be complete. Any figures shown are partial, not a total.' };
    default: return { label: 'Coverage unknown', tone: 'neutral', usable: false, explain: 'The server reported a coverage state this screen does not know.' };
  }
}

/** UTC calendar month [start, end) for an offset from the current UTC month (0 = current, -1 = previous). */
export function utcMonthPeriod(offset: number, now: Date = new Date()): { start: string; end: string; label: string } {
  const start = new Date(Date.UTC(now.getUTCFullYear(), now.getUTCMonth() + offset, 1));
  const end = new Date(Date.UTC(now.getUTCFullYear(), now.getUTCMonth() + offset + 1, 1));
  return { start: start.toISOString(), end: end.toISOString(), label: start.toLocaleString('en-GB', { month: 'long', year: 'numeric', timeZone: 'UTC' }) };
}
