import { useEffect, useRef, useState } from 'react';
import { useQuery } from '@tanstack/react-query';
import { CreditCard, ExternalLink, Info, Loader2, MessageSquare } from 'lucide-react';
import { Button } from '../../../components/ui/button';
import { Card } from '../../../components/ui/card';
import { useWorkspaceStore } from '../../../store/workspace.store';
import { BILLING_SUMMARY_STALE_MS, billingSummaryApi, billingSummaryKey } from '../api/billingSummaryApi';
import {
  utcMonthBefore, utcMonthKey, whatsappUsageApi, whatsappUsageCurrentKey, whatsappUsageMonthKey, type UtcMonth, type WhatsAppNumberUsage,
} from '../api/whatsappUsageApi';
import { META_BILLING_HUB_URL, clockOffsetMs, formatEstimate } from '../../../lib/billingDisplay';
import { useWhatsAppConnection } from '../../../hooks/useWhatsAppConnection';

/** Meta's four message types, in Meta's order, with what each one is in a restaurant's words. */
const MESSAGE_TYPES: { key: 'marketing' | 'utility' | 'authentication' | 'service'; label: string; hint: string; dot: string }[] = [
  { key: 'marketing', label: 'Marketing', hint: 'Offers and promotions: broadcasts and marketing templates.', dot: 'bg-warning' },
  { key: 'utility', label: 'Utility', hint: 'Templates about an order or an account, like order updates.', dot: 'bg-accent' },
  { key: 'authentication', label: 'Authentication', hint: 'One-time login codes sent to customers.', dot: 'bg-ink-muted' },
  { key: 'service', label: 'Service', hint: 'Replies while a customer is chatting with you.', dot: 'bg-accent-strong' },
];

/** Delivered messages per Meta type ("authentication_international" counts as authentication; anything else is not reported). */
function countsByType(byCategory: Record<string, number>): { counts: Record<string, number>; unreported: number } {
  const counts: Record<string, number> = { marketing: 0, utility: 0, authentication: 0, service: 0 };
  let unreported = 0;
  for (const [category, count] of Object.entries(byCategory ?? {})) {
    const key = category === 'authentication_international' ? 'authentication' : category;
    if (category === 'free_entry_point') continue;   // shown on its own line (messages from an ad or a page button)
    if (key in counts) counts[key] += count; else unreported += count;
  }
  return { counts, unreported };
}

/**
 * "At this pace about N by the end of the month": the month so far, scaled to the whole month. Only for the running month, only when the
 * whole month so far was counted, and only after the first day (too little to go on before that). The month's bounds come from the
 * server; the device clock is used only for how far into it we are.
 */
export function monthProjection(used: number, period: { start: string; end: string }, nowMs: number): number | null {
  const start = Date.parse(period.start);
  const end = Date.parse(period.end);
  if (!(end > start) || nowMs <= start + 86_400_000 || nowMs >= end) return null;
  return Math.round(used / ((nowMs - start) / (end - start)));
}

/** Re-renders every `intervalMs`; only used to notice that the SERVER clock passed a month end. */
function useTick(intervalMs: number): number {
  const [now, setNow] = useState(() => Date.now());
  useEffect(() => {
    const id = window.setInterval(() => setNow(Date.now()), intervalMs);
    return () => window.clearInterval(id);
  }, [intervalMs]);
  return now;
}

/** How often the open usage screens re-read the figures (0 turns it off); only while the tab is visible. Mutable only so a test can stop the timer. */
export const USAGE_REFRESH = { intervalMs: 10_000 };

/**
 * The SERVER's current UTC billing month and its usage. The request carries no period, so the server chooses the month by its own
 * clock; the device clock is never used to pick a month. While the page stays open, the month is re-read once when the server
 * clock (server_time of the billing snapshot plus the time elapsed since it arrived) passes the month's end.
 */
export function useCurrentWhatsAppUsage(workspaceId: string | undefined) {
  const summary = useQuery({ queryKey: billingSummaryKey(workspaceId), queryFn: billingSummaryApi.get, enabled: Boolean(workspaceId), staleTime: BILLING_SUMMARY_STALE_MS });
  const usage = useQuery({
    queryKey: whatsappUsageCurrentKey(workspaceId),
    queryFn: () => whatsappUsageApi.get(),
    enabled: Boolean(workspaceId),
    staleTime: 0,
    // Figures follow the conversation: re-read while the screen is open and visible (paused in a background tab).
    refetchInterval: USAGE_REFRESH.intervalMs > 0 ? USAGE_REFRESH.intervalMs : false,
  });
  const now = useTick(30_000);
  const reread = useRef<string | null>(null);
  const offset = summary.data ? clockOffsetMs(summary.data.server_time, summary.dataUpdatedAt) : null;
  const periodEnd = usage.data?.period.end ?? null;
  const rolledOver = offset !== null && periodEnd !== null && now + offset >= Date.parse(periodEnd);
  useEffect(() => {
    if (rolledOver && periodEnd && reread.current !== periodEnd) {
      reread.current = periodEnd;
      void usage.refetch();
    }
  }, [rolledOver, periodEnd, usage]);

  return usage;
}

/**
 * How much the captured delivery evidence supports for a reporting period, from the backend's own coverage status:
 *  - unavailable   capture is off (or the status is not one we know): no figure is shown, because nothing is being observed.
 *  - none_recorded capture is on but nothing has been recorded yet: not a confirmed zero.
 *  - incomplete    capture is on but started after the period began (or the period is older than the records kept): the messages that
 *                  WERE counted are shown, with one line saying that earlier messages are not included.
 *  - provisional   the current month is still running: the messages counted so far are shown.
 *  - complete      the whole period is covered: counts are shown normally.
 * The backend returns the counted messages in every case; this decides only how they may be presented. Nothing is invented.
 */
export type UsageMode = 'unavailable' | 'none_recorded' | 'incomplete' | 'provisional' | 'complete';

export function usageMode(coverage: { status: string }): UsageMode {
  switch (coverage.status) {
    case 'complete': return 'complete';
    case 'period_in_progress': return 'provisional';
    case 'before_first_retained_evidence':
    case 'out_of_retention': return 'incomplete';
    case 'no_evidence': return 'none_recorded';
    default: return 'unavailable';      // capture_disabled, and any status this screen does not know: fail closed
  }
}

/**
 * What the screen may present once Meta's own counts are merged in: when Meta's figures cover the whole period for every number,
 * messages from before delivery-report capture started are included, so an "incomplete" period reads as the running month (or a
 * complete one, for an earlier month). Every other state is unchanged.
 */
export function effectiveUsageMode(mode: UsageMode, numbers: { meta?: { covered: boolean } | null }[], isCurrentMonth: boolean): UsageMode {
  const metaCovers = numbers.length > 0 && numbers.every((n) => n.meta?.covered === true);
  if (mode === 'incomplete' && metaCovers) return isCurrentMonth ? 'provisional' : 'complete';
  return mode;
}

/** "5 minutes ago", "3 hours ago", "2 days ago" from an ISO time; null when the time cannot be read. */
export function timeAgo(iso: string | null | undefined, nowMs: number): string | null {
  if (!iso) return null;
  const then = Date.parse(iso);
  if (Number.isNaN(then)) return null;
  const minutes = Math.max(0, Math.round((nowMs - then) / 60_000));
  if (minutes < 1) return 'just now';
  if (minutes < 60) return `${minutes} minute${minutes === 1 ? '' : 's'} ago`;
  const hours = Math.round(minutes / 60);
  if (hours < 24) return `${hours} hour${hours === 1 ? '' : 's'} ago`;
  const days = Math.round(hours / 24);
  return `${days} day${days === 1 ? '' : 's'} ago`;
}

/** Whether counted messages may be shown at all. */
export const usageEvidenceUsable = (coverage: { status: string }): boolean => ['incomplete', 'provisional', 'complete'].includes(usageMode(coverage));

/** One short sentence about the data quality of a period, in the owner's words (empty when there is nothing to say). */
export function usageModeNotice(mode: UsageMode, label: string): string {
  switch (mode) {
    case 'unavailable': return `Usage unavailable. OrderPilot is not counting WhatsApp messages right now, so no figures are shown for ${label} (this is not a zero).`;
    case 'none_recorded': return `No WhatsApp messages have been counted for ${label} yet. This is not a confirmed zero.`;
    case 'incomplete': return `Counting started partway through ${label}, so messages sent before that are not included yet.`;
    case 'provisional': return `${label} is still running: the figures are counted so far.`;
    default: return '';
  }
}

/** A restaurant's number in words: the human-readable number only when OrderPilot's own connection record identifies it. */
export function useNumberLabel() {
  const { connection } = useWhatsAppConnection();
  return (phoneNumberId: string): { primary: string; secondary: string | null; connected: boolean } =>
    connection?.metaPhoneNumberId === phoneNumberId && connection.phone
      ? { primary: connection.phone, secondary: `Meta number ID ${phoneNumberId}`, connected: connection.status === 'connected' }
      : { primary: `Meta number ID ${phoneNumberId}`, secondary: null, connected: false };
}

/** "1 January" style: the first day of the month after `periodEnd`'s month start, i.e. when the free allowance resets. */
function resetDayLabel(periodEnd: string | null): string | null {
  if (!periodEnd) return null;
  return new Intl.DateTimeFormat('en-PK', { day: 'numeric', month: 'short', timeZone: 'UTC' }).format(new Date(periodEnd));
}

/** How urgent the payment banner is, from the free messages left on the number that has the fewest: plenty, low (20% or less), none. */
export type PaymentUrgency = 'calm' | 'low' | 'out';

export function paymentUrgency(allowances: { allowance_limit: number; allowance_remaining: number }[]): PaymentUrgency {
  const known = allowances.filter((a) => a.allowance_limit > 0);
  if (known.some((a) => a.allowance_remaining <= 0)) return 'out';
  if (known.some((a) => a.allowance_remaining / a.allowance_limit <= 0.2)) return 'low';
  return 'calm';
}

const URGENCY_STYLE: Record<PaymentUrgency, { card: string; icon: string; title: string }> = {
  calm: { card: 'border-line', icon: 'bg-accent-soft text-accent border-accent/30', title: 'Add a payment method to your WhatsApp account on Meta' },
  low: { card: 'border-warning/40 bg-warning-soft/40', icon: 'bg-warning-soft text-warning border-warning/30', title: 'Your free WhatsApp messages are running out: add a payment method on Meta' },
  out: { card: 'border-danger/40 bg-danger-soft/40', icon: 'bg-danger-soft text-danger border-danger/30', title: 'Your free WhatsApp messages are used up: add a payment method on Meta' },
};

/** The Meta payment-method banner: shown unless every number is billed by Meta to OrderPilot (then the restaurant has nothing to add). */
function MetaPaymentCard({ numbers, freeLimit, urgency }: { numbers: WhatsAppNumberUsage[]; freeLimit: number | null; urgency: PaymentUrgency }) {
  const allOrderPilotBilled = numbers.length > 0 && numbers.every((n) => n.meta_bills === 'orderpilot');
  const style = URGENCY_STYLE[urgency];
  if (allOrderPilotBilled) {
    return (
      <Card className="p-4 sm:p-5" data-testid="meta-billing-card">
        <p className="text-sm text-ink" data-testid="meta-billing-orderpilot">
          Meta bills OrderPilot for your WhatsApp number, so there is no payment method for you to add. These charges are never taken from your OrderPilot wallet.
        </p>
      </Card>
    );
  }
  return (
    <Card className={`p-4 sm:p-5 ${style.card}`} data-testid="meta-billing-card" data-urgency={urgency}>
      <div className="flex flex-wrap items-start justify-between gap-3">
        <div className="flex gap-3 min-w-0 flex-1 basis-full sm:basis-0">
          <span className={`rounded-xl border p-2 h-fit ${style.icon}`} aria-hidden="true"><CreditCard className="w-4 h-4" /></span>
          <div className="min-w-0 space-y-1">
            <h3 className="text-sm font-semibold text-ink" data-testid="meta-billing-title">{style.title}</h3>
            <p className="text-sm leading-5 text-ink" data-testid="meta-billing-why">
              {freeLimit !== null ? `${freeLimit.toLocaleString('en-PK')} service messages per number are free each month.` : 'Only a limited number of service messages are free each month.'}
              {' '}After that Meta charges for each message, and Meta can stop delivering your replies and order updates if no payment method is on file.
            </p>
            <p className="text-xs leading-5 text-ink-muted">
              You add the card on Meta&apos;s website, in the Messaging account of your number. OrderPilot never sees your card, cannot tell whether one is added, and never takes these charges from your OrderPilot wallet.
            </p>
          </div>
        </div>
        <a
          href={META_BILLING_HUB_URL} target="_blank" rel="noopener noreferrer" data-testid="open-meta-billing"
          className="inline-flex items-center gap-2 min-h-10 rounded-lg bg-accent hover:bg-accent-strong text-white text-sm font-semibold px-4 shrink-0 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-accent/30"
        >
          Add payment method <ExternalLink className="w-4 h-4" aria-hidden="true" />
        </a>
      </div>
    </Card>
  );
}

/**
 * WhatsApp message usage: per Meta business number, how many of the month's free service messages are used, how many messages were
 * delivered and how many Meta bills, plus Meta's estimated charge. Nothing here is charged to the OrderPilot wallet. Usage that is not
 * being counted is "unavailable", never zero. "This month" is the server's UTC month; a chosen earlier month stays that month.
 */
export function BillingWhatsAppUsage() {
  const workspaceId = useWorkspaceStore((s) => s.currentWorkspace.id);
  const current = useCurrentWhatsAppUsage(workspaceId);
  const { connection } = useWhatsAppConnection();
  const numberLabel = useNumberLabel();
  const [pinned, setPinned] = useState<UtcMonth | null>(null);
  const pinnedUsage = useQuery({
    queryKey: whatsappUsageMonthKey(workspaceId, pinned?.key ?? 'none'),
    queryFn: () => whatsappUsageApi.get(pinned!),
    enabled: Boolean(workspaceId) && pinned !== null,
    staleTime: 60_000,
  });
  const usage = pinned ? pinnedUsage : current;
  const data = usage.data;
  const periodStart = data?.period.start ?? pinned?.start ?? null;
  const monthKey = periodStart ? utcMonthKey(periodStart) : null;
  const label = periodStart
    ? new Intl.DateTimeFormat('en-PK', { month: 'long', year: 'numeric', timeZone: 'UTC' }).format(new Date(periodStart))
    : 'this month';
  // "Last month" is fixed when chosen, from the server's current month: it never shifts if the month changes meanwhile.
  const chooseLastMonth = () => {
    if (current.data) setPinned(utcMonthBefore(current.data.period.start, 1));
  };
  const isCurrentMonth = pinned === null;
  const mode: UsageMode = data ? effectiveUsageMode(usageMode(data.evidence_coverage), data.numbers, isCurrentMonth) : 'unavailable';
  const usable = data ? usageEvidenceUsable(data.evidence_coverage) : false;
  const resetsOn = isCurrentMonth ? resetDayLabel(data?.period.end ?? null) : null;
  const freeLimit = (() => {
    const limits = (data?.numbers ?? []).map((n) => (monthKey ? n.free_service_allowance[monthKey]?.allowance_limit : undefined)).filter((v): v is number => typeof v === 'number');
    return limits.length > 0 && limits.every((v) => v === limits[0]) ? limits[0] : null;
  })();

  return (
    <div className="space-y-4" data-testid="billing-whatsapp-usage">
      <Card className="p-4 sm:p-5 space-y-3">
        <div className="flex flex-wrap items-center justify-between gap-3">
          <p className="text-base font-semibold text-ink flex items-center gap-2">
            <span className="rounded-xl bg-accent-soft text-accent border border-accent/30 p-2" aria-hidden="true"><MessageSquare className="w-4 h-4" /></span>
            {label}
          </p>
          <div className="inline-flex rounded-lg border border-line p-0.5 bg-counter" role="group" aria-label="Choose month">
            <Button variant={pinned === null ? 'default' : 'ghost'} size="sm" className="rounded-lg min-h-11 sm:min-h-9" aria-pressed={pinned === null} onClick={() => setPinned(null)}>This month</Button>
            <Button variant={pinned !== null ? 'default' : 'ghost'} size="sm" className="rounded-lg min-h-11 sm:min-h-9" aria-pressed={pinned !== null} onClick={chooseLastMonth} disabled={!current.data}>Last month</Button>
          </div>
        </div>
        {usage.isLoading && <p className="text-xs text-ink-muted flex items-center gap-2"><Loader2 className="w-3.5 h-3.5 animate-spin" aria-hidden="true" /> Loading usage…</p>}
        {usage.isError && (
          <div role="status" className="flex flex-wrap items-center gap-2 text-xs text-danger" data-testid="usage-error">
            <span>Your WhatsApp usage could not be loaded.</span>
            <Button variant="outline" size="sm" onClick={() => usage.refetch()}>Retry usage</Button>
          </div>
        )}
        {data && mode !== 'complete' && mode !== 'provisional' && (
          <p
            className={`text-xs leading-5 rounded-xl border p-3 flex gap-2 ${mode === 'incomplete' ? 'border-line bg-counter/60 text-ink' : 'border-warning/30 bg-warning-soft text-warning'}`}
            role="status" data-testid="usage-coverage" data-mode={mode}
          >
            <Info className="w-4 h-4 shrink-0 mt-0.5" aria-hidden="true" />
            <span data-testid={mode === 'unavailable' ? 'usage-unavailable' : mode === 'none_recorded' ? 'usage-unconfirmed' : 'usage-mode-notice'}>
              {usageModeNotice(mode, label)}
            </span>
          </p>
        )}
        {data && mode === 'provisional' && data.numbers.length === 0 && (
          <p className="text-sm text-ink-muted py-2" role="status" data-testid="usage-coverage" data-mode={mode}>
            <span data-testid="usage-unconfirmed">No WhatsApp messages have been delivered so far in {label}. This is not a final zero: the month is still running.</span>
          </p>
        )}
        {data && data.numbers.length === 0 && data.evidence_coverage.complete && (
          <p className="text-sm text-ink-muted py-4 text-center" data-testid="usage-empty">No WhatsApp messages were delivered from your numbers in {label}.</p>
        )}
      </Card>

      {data?.numbers.map((n) => {
        const allowance = monthKey ? n.free_service_allowance[monthKey] : undefined;
        const estimate = formatEstimate(n.estimated_meta_charges);
        const undetermined = n.unknown_pricing + n.conflicting_pricing;
        const who = numberLabel(n.phone_number_id);
        const unavailable = <span className="text-base font-semibold text-warning" data-testid="metric-unavailable">Unavailable</span>;
        const pct = allowance && allowance.allowance_limit > 0 ? Math.min(100, Math.round((allowance.allowance_used / allowance.allowance_limit) * 100)) : 0;
        const { counts, unreported } = countsByType(n.delivered_by_category);
        const projection = isCurrentMonth && data && allowance && (mode === 'provisional' || mode === 'complete')
          ? monthProjection(allowance.allowance_used, data.period, Date.now()) : null;
        const charge = !usable
          ? 'Unavailable'
          : estimate
            ? `${estimate.startsWith('<') ? estimate : `≈ ${estimate}`} ${n.meta?.cost_reported ? '(from Meta)' : '(estimate)'}`
            : n.billable > 0 ? 'Not priced yet' : 'No charge';
        const updated = timeAgo(n.meta?.synced_at, Date.now());
        const entryPoint = Number(n.delivered_by_category?.free_entry_point ?? 0);
        return (
          <Card key={n.phone_number_id} className="p-4 sm:p-5 space-y-4" data-testid="usage-number" data-number={n.phone_number_id}>
            <div className="flex flex-wrap items-start justify-between gap-3">
              <div className="flex flex-wrap items-center gap-2 min-w-0">
                <p className="text-sm font-semibold text-ink break-all" data-testid="number-label" title={who.secondary ?? undefined}>{who.primary}</p>
                {who.connected && <span className="text-[11px] font-medium px-2 py-0.5 rounded-full bg-accent-soft text-accent border border-accent/30">Connected</span>}
              </div>
              <div className="text-right">
                <p className="text-2xl font-bold text-ink tabular-nums leading-none" data-testid="delivered">{usable ? n.delivered.toLocaleString('en-PK') : unavailable}</p>
                <p className="text-xs text-ink-muted mt-1">messages delivered</p>
              </div>
            </div>

            {usable && allowance && connection?.transport === 'meta_cloud' && (
              <div className="space-y-2" data-testid="free-allowance">
                <div className="flex flex-wrap items-baseline justify-between gap-2">
                  <p className="text-sm font-semibold text-ink">Free service messages{isCurrentMonth ? ' this month' : ` in ${label}`}</p>
                  <p className="text-sm font-semibold text-ink tabular-nums" data-testid="allowance-remaining">
                    {allowance.allowance_remaining.toLocaleString('en-PK')} of {allowance.allowance_limit.toLocaleString('en-PK')} left
                  </p>
                </div>
                <div className="h-2 rounded-full bg-counter overflow-hidden" role="progressbar" aria-label="Free service messages used" aria-valuemin={0} aria-valuemax={allowance.allowance_limit} aria-valuenow={allowance.allowance_used}>
                  <div className={`h-full rounded-full ${pct >= 90 ? 'bg-danger' : pct >= 80 ? 'bg-warning' : 'bg-accent'}`} style={{ width: `${Math.max(pct, allowance.allowance_used > 0 ? 2 : 0)}%` }} />
                </div>
                <p className="text-xs text-ink" data-testid="count-caption">
                  {allowance.allowance_used.toLocaleString('en-PK')} used{resetsOn ? ` · resets on ${resetsOn}` : ''}{mode === 'incomplete' ? ' · earlier messages not included' : ''}
                  {projection !== null && <span data-testid="allowance-projection"> · at this pace about {projection.toLocaleString('en-PK')} by the end of the month</span>}
                </p>
                <p className="text-[11px] text-ink-muted">The limit is set by Meta, and Meta&apos;s own count is final.</p>
              </div>
            )}

            <div className="grid grid-cols-2 lg:grid-cols-4 gap-3 text-xs" data-testid="delivered-by-category" aria-label="Delivered messages by type">
              {MESSAGE_TYPES.map((t) => (
                <div key={t.key} className="rounded-xl bg-counter p-3" data-testid={`type-${t.key}`}>
                  <p className="text-ink-muted flex items-center gap-1.5"><span className={`w-2 h-2 rounded-sm ${t.dot}`} aria-hidden="true" />{t.label}</p>
                  <p className="text-lg font-bold text-ink tabular-nums" data-testid={t.key === 'service' ? 'allowance' : undefined}>
                    {!usable ? unavailable : t.key === 'service' && allowance ? allowance.service_delivered.toLocaleString('en-PK') : counts[t.key].toLocaleString('en-PK')}
                  </p>
                  <p className="text-ink-muted leading-4">{t.hint}</p>
                  {usable && n.billable_by_category[t.key] ? <p className="text-ink mt-1">{n.billable_by_category[t.key].toLocaleString('en-PK')} billed</p> : null}
                </div>
              ))}
            </div>

            {connection?.transport === 'meta_cloud' && (
              <p className="text-sm text-ink flex flex-wrap gap-x-1">
                <span className="text-ink-muted">Billed by Meta:</span>
                <strong className="tabular-nums" data-testid="billable">{usable ? n.billable.toLocaleString('en-PK') : 'Unavailable'}</strong>
                <span className="text-ink-muted">·</span>
                <span data-testid="estimate">{charge}</span>
              </p>
            )}
            {usable && entryPoint > 0 && <p className="text-xs text-ink-muted" data-testid="free-entry-point">{entryPoint.toLocaleString('en-PK')} message{entryPoint === 1 ? '' : 's'} sent in a free window opened by an ad or a page button (free).</p>}
            {n.delivery_reports && isCurrentMonth && (
              <p
                className={`text-[11px] ${n.delivery_reports.last_received_at ? 'text-ink-muted' : 'text-warning'}`}
                data-testid="delivery-reports"
              >
                {n.delivery_reports.last_received_at
                  ? `Last delivery report from Meta: ${timeAgo(n.delivery_reports.last_received_at, Date.now()) ?? 'unknown'} (${n.delivery_reports.last_hour.toLocaleString('en-PK')} in the last hour).`
                  : 'No delivery report from Meta has reached OrderPilot yet.'}
                {typeof n.sent_by_orderpilot === 'number' && ` OrderPilot has sent ${n.sent_by_orderpilot.toLocaleString('en-PK')} ${n.sent_by_orderpilot === 1 ? 'reply' : 'replies'} from this number this month; each one is counted the moment it is sent.`}
              </p>
            )}
            {usable && n.meta && !n.meta.failing && updated && (
              <p className="text-[11px] text-ink-muted" data-testid="meta-updated">Updated from Meta {updated}. Meta can take a few hours to include the newest messages; delivery reports fill that gap.</p>
            )}
            {usable && n.meta?.failing && (
              <p className="text-[11px] text-warning" data-testid="meta-failing">Meta&apos;s own counts could not be read just now, so these figures come from delivery reports only. OrderPilot tries again every hour.</p>
            )}
            {usable && unreported > 0 && <p className="text-xs text-ink-muted">{unreported.toLocaleString('en-PK')} delivered message{unreported === 1 ? '' : 's'} without a type from Meta.</p>}
            {usable && undetermined > 0 && <p className="text-xs text-warning">{undetermined} delivered message{undetermined === 1 ? '' : 's'} without clear pricing from Meta (not counted as free or billed).</p>}
            {usable && n.meta_bills === 'orderpilot' && <p className="text-[11px] text-ink-muted" data-testid="meta-bills">Meta bills OrderPilot for this number.</p>}
            {usable && n.meta_bills === 'you_directly' && <p className="text-[11px] text-ink-muted" data-testid="meta-bills">Meta bills your own Messaging account for this number.</p>}
          </Card>
        );
      })}

      {data && isCurrentMonth && connection?.transport === 'meta_cloud' && connection?.status === 'connected' && (
        <MetaPaymentCard
          numbers={data.numbers}
          freeLimit={freeLimit}
          urgency={paymentUrgency(data.numbers.map((n) => (monthKey ? n.free_service_allowance[monthKey] : undefined)).filter((a): a is NonNullable<typeof a> => Boolean(a)))}
        />
      )}

      {data && isCurrentMonth && connection?.transport === 'baileys' && connection?.status === 'connected' && (
        <Card className="p-4 sm:p-5" data-testid="baileys-connection-info">
          <p className="text-sm text-ink-muted">
            Your WhatsApp is linked by QR (WhatsApp Web). Meta does not charge per message on this connection, so there is no free-message allowance or Meta payment method to manage.
          </p>
        </Card>
      )}

      {data && isCurrentMonth && (!connection || connection.status !== 'connected') && (
        <Card className="p-4 sm:p-5" data-testid="no-connection-info">
          <p className="text-sm text-ink-muted">
            To manage WhatsApp billing, connect your WhatsApp number in <strong>Settings → WhatsApp</strong>.
          </p>
        </Card>
      )}

      <details className="rounded-xl border border-line bg-paper p-4 text-xs leading-5 text-ink" data-testid="usage-disclaimer">
        <summary className="cursor-pointer text-sm font-semibold text-ink">How this is counted</summary>
        <div className="space-y-2 pt-2">
          <p>A reply counts the moment OrderPilot sends it to Meta. OrderPilot also reads Meta&apos;s own message counts every hour and counts the delivery reports Meta sends. For days older than about two days Meta&apos;s own number is final and replaces ours; for newer days the larger of the two is shown, so nothing is counted twice.</p>
          <p>A message that was sent but never reached the customer can show for a day or two before Meta&apos;s final number corrects it.</p>
          <p>Meta&apos;s own invoice is the final amount. Charges marked &quot;from Meta&quot; are Meta&apos;s approximate figures; others are estimates from Meta&apos;s published rates.</p>
          <p>These charges are separate from OrderPilot commission: nothing here is charged to your OrderPilot wallet.</p>
          <p>The monthly free allowance is for <strong>service</strong> messages only (replies while a customer is chatting with you); it is not a limit on how many messages you can send.</p>
          <p>Months here are UTC calendar months (they start at 5:00 am Pakistan time). Meta may count its own month in your Messaging account&apos;s timezone, so its numbers can differ slightly.</p>
        </div>
      </details>
    </div>
  );
}
