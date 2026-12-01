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

const CATEGORY: Record<string, string> = {
  service: 'Service (replies while a customer chats)', utility: 'Utility templates', marketing: 'Marketing templates',
  authentication: 'Authentication templates', authentication_international: 'Authentication (international)', unknown: 'Not reported by Meta',
};

/** Re-renders every `intervalMs`; only used to notice that the SERVER clock passed a month end. */
function useTick(intervalMs: number): number {
  const [now, setNow] = useState(() => Date.now());
  useEffect(() => {
    const id = window.setInterval(() => setNow(Date.now()), intervalMs);
    return () => window.clearInterval(id);
  }, [intervalMs]);
  return now;
}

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
    staleTime: 60_000,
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

/** The Meta payment-method banner: shown unless every number is billed by Meta to OrderPilot (then the restaurant has nothing to add). */
function MetaPaymentCard({ numbers, freeLimit }: { numbers: WhatsAppNumberUsage[]; freeLimit: number | null }) {
  const allOrderPilotBilled = numbers.length > 0 && numbers.every((n) => n.meta_bills === 'orderpilot');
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
    <Card className="p-4 sm:p-5 border-warning/40 bg-warning-soft/40" data-testid="meta-billing-card">
      <div className="flex flex-wrap items-start justify-between gap-3">
        <div className="flex gap-3 min-w-0 flex-1 basis-full sm:basis-0">
          <span className="rounded-xl bg-warning-soft text-warning border border-warning/30 p-2 h-fit" aria-hidden="true"><CreditCard className="w-4 h-4" /></span>
          <div className="min-w-0 space-y-1">
            <h3 className="text-sm font-semibold text-ink">Add a payment method to your WhatsApp account on Meta</h3>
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
  const mode: UsageMode = data ? usageMode(data.evidence_coverage) : 'unavailable';
  const usable = data ? usageEvidenceUsable(data.evidence_coverage) : false;
  const isCurrentMonth = pinned === null;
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
            {label} <span className="text-xs font-medium text-ink-muted">(UTC calendar month)</span>
          </p>
          <div className="inline-flex rounded-full border border-line p-0.5 bg-counter" role="group" aria-label="Choose month">
            <Button variant={pinned === null ? 'default' : 'ghost'} size="sm" className="rounded-full min-h-9" aria-pressed={pinned === null} onClick={() => setPinned(null)}>This month</Button>
            <Button variant={pinned !== null ? 'default' : 'ghost'} size="sm" className="rounded-full min-h-9" aria-pressed={pinned !== null} onClick={chooseLastMonth} disabled={!current.data}>Last month</Button>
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

      {data && isCurrentMonth && <MetaPaymentCard numbers={data.numbers} freeLimit={freeLimit} />}

      {data?.numbers.map((n) => {
        const allowance = monthKey ? n.free_service_allowance[monthKey] : undefined;
        const estimate = formatEstimate(n.estimated_meta_charges);
        const undetermined = n.unknown_pricing + n.conflicting_pricing;
        const who = numberLabel(n.phone_number_id);
        const unavailable = <span className="text-base font-semibold text-warning" data-testid="metric-unavailable">Unavailable</span>;
        const pct = allowance && allowance.allowance_limit > 0 ? Math.min(100, Math.round((allowance.allowance_used / allowance.allowance_limit) * 100)) : 0;
        const charge = !usable
          ? 'Unavailable'
          : estimate
            ? (estimate.startsWith('<') ? estimate : `≈ ${estimate}`)
            : n.billable > 0 ? 'Not priced yet' : 'No charge';
        return (
          <Card key={n.phone_number_id} className="p-4 sm:p-5 space-y-4" data-testid="usage-number" data-number={n.phone_number_id}>
            <div className="flex flex-wrap items-center gap-2">
              <p className="text-sm font-semibold text-ink break-all" data-testid="number-label">{who.primary}</p>
              {who.connected && <span className="text-[11px] font-medium px-2 py-0.5 rounded-full bg-accent-soft text-accent border border-accent/30">Connected</span>}
              {who.secondary && <p className="basis-full text-xs text-ink-muted font-mono break-all">{who.secondary}</p>}
            </div>

            {usable && allowance && (
              <div className="space-y-2" data-testid="free-allowance">
                <div className="flex flex-wrap items-baseline justify-between gap-2">
                  <p className="text-sm font-semibold text-ink">Free service messages{isCurrentMonth ? ' this month' : ` in ${label}`}</p>
                  <p className="text-sm font-semibold text-ink tabular-nums" data-testid="allowance-remaining">
                    {allowance.allowance_remaining.toLocaleString('en-PK')} of {allowance.allowance_limit.toLocaleString('en-PK')} left
                  </p>
                </div>
                <div className="h-2 rounded-full bg-counter overflow-hidden" role="progressbar" aria-label="Free service messages used" aria-valuemin={0} aria-valuemax={allowance.allowance_limit} aria-valuenow={allowance.allowance_used}>
                  <div className={`h-full rounded-full ${pct >= 90 ? 'bg-danger' : pct >= 75 ? 'bg-warning' : 'bg-accent'}`} style={{ width: `${Math.max(pct, allowance.allowance_used > 0 ? 2 : 0)}%` }} />
                </div>
                <p className="text-xs text-ink-muted" data-testid="count-caption">
                  {allowance.allowance_used.toLocaleString('en-PK')} used{resetsOn ? ` · resets on ${resetsOn}` : ''}
                  {mode === 'incomplete' ? ' · earlier messages not included' : ''}. The limit is set by Meta, and Meta&apos;s own count is final.
                </p>
              </div>
            )}

            <div className="grid grid-cols-1 sm:grid-cols-3 gap-3 text-xs">
              <div className="rounded-xl bg-counter p-3">
                <p className="text-ink-muted">Service messages</p>
                <p className="text-lg font-bold text-ink tabular-nums" data-testid="allowance">{!usable ? unavailable : allowance ? allowance.service_delivered.toLocaleString('en-PK') : '—'}</p>
                <p className="text-ink-muted">Replies while a customer is chatting</p>
              </div>
              <div className="rounded-xl bg-counter p-3">
                <p className="text-ink-muted">All messages delivered</p>
                <p className="text-lg font-bold text-ink tabular-nums" data-testid="delivered">{usable ? n.delivered.toLocaleString('en-PK') : unavailable}</p>
                <p className="text-ink-muted">Every kind, failed ones excluded</p>
              </div>
              <div className="rounded-xl bg-counter p-3">
                <p className="text-ink-muted">Billed by Meta</p>
                <p className="text-lg font-bold text-ink tabular-nums" data-testid="billable">{usable ? n.billable.toLocaleString('en-PK') : unavailable}</p>
                <p className="text-ink-muted" data-testid="estimate">{charge}{usable && estimate ? ' (estimate)' : ''}</p>
              </div>
            </div>
            {usable && undetermined > 0 && <p className="text-xs text-warning">{undetermined} delivered message{undetermined === 1 ? '' : 's'} without clear pricing from Meta (not counted as free or billed).</p>}

            {usable && (Object.keys(n.delivered_by_category ?? {}).length > 0 || n.meta_bills !== 'not_confirmed') && (
              <details className="rounded-xl border border-line p-3 text-xs text-ink">
                <summary className="cursor-pointer text-sm font-semibold text-ink">By type</summary>
                <div className="space-y-2 pt-2">
                  {Object.keys(n.delivered_by_category ?? {}).length > 0 && (
                    <ul className="space-y-0.5" aria-label="Delivered messages by category" data-testid="delivered-by-category">
                      {Object.entries(n.delivered_by_category).map(([category, count]) => (
                        <li key={category}>
                          {CATEGORY[category] ?? category}: {count.toLocaleString('en-PK')}
                          {n.billable_by_category[category] ? ` (${n.billable_by_category[category].toLocaleString('en-PK')} billed)` : ''}
                        </li>
                      ))}
                    </ul>
                  )}
                  {n.meta_bills === 'orderpilot' && <p className="text-[11px] text-ink-muted" data-testid="meta-bills">Meta bills OrderPilot for this number.</p>}
                  {n.meta_bills === 'you_directly' && <p className="text-[11px] text-ink-muted" data-testid="meta-bills">Meta bills your own Messaging account for this number.</p>}
                </div>
              </details>
            )}
          </Card>
        );
      })}

      <details className="rounded-xl border border-line bg-paper p-4 text-xs leading-5 text-ink" data-testid="usage-disclaimer">
        <summary className="cursor-pointer text-sm font-semibold text-ink">How this is counted</summary>
        <div className="space-y-2 pt-2">
          <p>OrderPilot counts your WhatsApp messages from the delivery reports Meta sends. Meta&apos;s own invoice is the final amount, and charges shown here are estimates from Meta&apos;s published rates.</p>
          <p>These charges are separate from OrderPilot commission: nothing here is charged to your OrderPilot wallet.</p>
          <p>The monthly free allowance is for <strong>service</strong> messages only (replies while a customer is chatting with you); it is not a limit on how many messages you can send. Months here are UTC calendar months.</p>
        </div>
      </details>
    </div>
  );
}
