import { useEffect, useRef, useState } from 'react';
import { useQuery } from '@tanstack/react-query';
import { ExternalLink, Info, Loader2, MessageSquare } from 'lucide-react';
import { Button } from '../../../components/ui/button';
import { Card } from '../../../components/ui/card';
import { useWorkspaceStore } from '../../../store/workspace.store';
import { BILLING_SUMMARY_STALE_MS, billingSummaryApi, billingSummaryKey } from '../api/billingSummaryApi';
import {
  utcMonthBefore, utcMonthKey, whatsappUsageApi, whatsappUsageCurrentKey, whatsappUsageMonthKey, type UtcMonth,
} from '../api/whatsappUsageApi';
import { META_BILLING_HUB_URL, clockOffsetMs, formatEstimate, metaBillsLabel } from '../../../lib/billingDisplay';
import { useWhatsAppConnection } from '../../../hooks/useWhatsAppConnection';

const CATEGORY: Record<string, string> = {
  service: 'Service (customer replies)', utility: 'Utility templates', marketing: 'Marketing templates',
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
 *                  WERE observed are shown, labelled as observed only, never as a total.
 *  - provisional   the current month is still running: the messages observed so far are shown as provisional.
 *  - complete      the whole period is covered: counts are shown normally.
 * The backend returns the observed counts in every case; this decides only how they may be presented. Nothing is invented or estimated.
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

/** Whether observed counts may be shown at all (provisional and incomplete ones are labelled as such). */
export const usageEvidenceUsable = (coverage: { status: string }): boolean => ['incomplete', 'provisional', 'complete'].includes(usageMode(coverage));

/** The sentence that explains the data quality of a period, in the owner's words. */
export function usageModeNotice(mode: UsageMode, label: string): string {
  switch (mode) {
    case 'unavailable': return `Usage unavailable. OrderPilot is not recording Meta's delivery reports right now, so no figures are shown for ${label}, and this is not a zero.`;
    case 'none_recorded': return `No usage has been recorded for ${label} yet. This is not a confirmed zero.`;
    case 'incomplete': return `Incomplete: OrderPilot did not record Meta's delivery reports for the whole of ${label}. The figures show only the messages that were observed and are not totals.`;
    case 'provisional': return `Provisional: ${label} is still in progress. The figures are counted so far and will change.`;
    default: return '';
  }
}

/** A restaurant's number in words: the human-readable number only when OrderPilot's own connection record identifies it. */
export function useNumberLabel() {
  const { connection } = useWhatsAppConnection();
  return (phoneNumberId: string): { primary: string; secondary: string | null } =>
    connection?.metaPhoneNumberId === phoneNumberId && connection.phone
      ? { primary: connection.phone, secondary: `Meta number ID ${phoneNumberId}` }
      : { primary: `Meta number ID ${phoneNumberId}`, secondary: null };
}

/**
 * WhatsApp message usage (secondary report): per Meta business number, the eligible service messages counted so far in the UTC
 * reporting month, delivered and billable messages, and ESTIMATED Meta charges. It never presents the count as Meta's authoritative
 * allowance: Meta's billing month follows the Messaging account's own timezone, which OrderPilot does not know, and Meta's own record
 * decides. Unknown or uncaptured usage is "unavailable or incomplete", never zero, and nothing is ever charged to the OrderPilot wallet.
 * "This month" is the server's month; a chosen earlier month stays exactly the month that was chosen.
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
  const verifiedDirect = Boolean(data?.numbers.some((n) => n.ownership_verified === true && n.meta_bills === 'you_directly'));

  return (
    <div className="space-y-4" data-testid="billing-whatsapp-usage">
      <Card className="p-4 sm:p-5 space-y-3">
        <div className="flex flex-wrap items-center justify-between gap-3">
          <div>
            <p className="text-base font-semibold text-slate-900 flex items-center gap-2">
              <span className="rounded-xl bg-emerald-50 text-[#16A34A] border border-emerald-200/60 p-2" aria-hidden="true"><MessageSquare className="w-4 h-4" /></span>
              {label} <span className="text-xs font-medium text-slate-500">(UTC calendar month)</span>
            </p>
          </div>
          <div className="inline-flex rounded-full border border-slate-200 p-0.5 bg-slate-50" role="group" aria-label="Choose month">
            <Button variant={pinned === null ? 'default' : 'ghost'} size="sm" className="rounded-full min-h-9" aria-pressed={pinned === null} onClick={() => setPinned(null)}>This month</Button>
            <Button variant={pinned !== null ? 'default' : 'ghost'} size="sm" className="rounded-full min-h-9" aria-pressed={pinned !== null} onClick={chooseLastMonth} disabled={!current.data}>Last month</Button>
          </div>
        </div>
        <p className="text-xs leading-5 rounded-xl border border-sky-200 bg-sky-50/60 text-sky-900 p-3 flex gap-2" data-testid="usage-disclaimer">
          <Info className="w-4 h-4 shrink-0 mt-0.5" aria-hidden="true" />
          <span>
            This is a report of your WhatsApp messages, counted from Meta&apos;s delivery reports. Meta charges are estimates from Meta&apos;s published rates; Meta&apos;s own invoice is the final amount. They are separate from OrderPilot commission, and nothing here is charged to your OrderPilot wallet.
            The monthly free tier is for eligible <strong>service</strong> messages only; it is not a limit on how many messages you can send.
          </span>
        </p>
        {usage.isLoading && <p className="text-xs text-slate-500 flex items-center gap-2"><Loader2 className="w-3.5 h-3.5 animate-spin" aria-hidden="true" /> Loading usage…</p>}
        {usage.isError && (
          <div role="status" className="flex flex-wrap items-center gap-2 text-xs text-red-700" data-testid="usage-error">
            <span>Your WhatsApp usage could not be loaded.</span>
            <Button variant="outline" size="sm" onClick={() => usage.refetch()}>Retry usage</Button>
          </div>
        )}
        {data && mode !== 'complete' && (
          <p className="text-xs leading-5 rounded-xl border border-amber-200 bg-amber-50 text-amber-900 p-3" role="status" data-testid="usage-coverage" data-mode={mode}>
            <span data-testid={mode === 'unavailable' ? 'usage-unavailable' : mode === 'none_recorded' || (mode === 'provisional' && data.numbers.length === 0) ? 'usage-unconfirmed' : 'usage-mode-notice'}>
              {mode === 'provisional' && data.numbers.length === 0
                ? `No delivered messages have been observed so far in ${label}. This is not a final zero: the month is still in progress. `
                : `${usageModeNotice(mode, label)} `}
            </span>
            {data.evidence_coverage.note ?? ''}
          </p>
        )}
        {data && data.numbers.length === 0 && data.evidence_coverage.complete && (
          <p className="text-sm text-slate-500 py-4 text-center" data-testid="usage-empty">No Meta WhatsApp messages were recorded for your numbers in {label}.</p>
        )}
      </Card>

      {data?.numbers.map((n) => {
        const allowance = monthKey ? n.free_service_allowance[monthKey] : undefined;
        const estimate = formatEstimate(n.estimated_meta_charges);
        const undetermined = n.unknown_pricing + n.conflicting_pricing;
        const who = numberLabel(n.phone_number_id);
        const unavailable = <span className="text-base font-semibold text-amber-800" data-testid="metric-unavailable">Unavailable</span>;
        return (
          <Card key={n.phone_number_id} className="p-4 sm:p-5 space-y-4" data-testid="usage-number" data-number={n.phone_number_id}>
            <div className="flex flex-wrap items-start justify-between gap-2">
              <div className="min-w-0">
                <p className="text-sm font-semibold text-slate-900 break-all" data-testid="number-label">{who.primary}</p>
                {who.secondary && <p className="text-xs text-slate-500 font-mono break-all">{who.secondary}</p>}
              </div>
              <span className="text-[11px] font-medium px-2 py-0.5 rounded-full bg-slate-100 text-slate-700" data-testid="meta-bills">{metaBillsLabel(n.meta_bills)}</span>
            </div>
            <div className="grid grid-cols-1 sm:grid-cols-3 gap-3 text-xs">
              <div className="rounded-xl bg-slate-50 p-3">
                <p className="text-slate-500">Service messages counted</p>
                <p className="text-lg font-bold text-slate-900 tabular-nums" data-testid="allowance">{!usable ? unavailable : allowance ? allowance.service_delivered.toLocaleString('en-PK') : '—'}</p>
                <p className="text-slate-500" data-testid="count-caption">{mode === 'complete' ? 'Eligible for the free tier (Meta decides)' : mode === 'provisional' ? 'Counted so far this month (provisional)' : mode === 'incomplete' ? 'Observed only, not a total' : 'Not captured for this period'}</p>
              </div>
              <div className="rounded-xl bg-slate-50 p-3">
                <p className="text-slate-500">Delivered (all kinds){mode === 'complete' ? '' : mode === 'provisional' ? ', so far' : ', observed'}</p>
                <p className="text-lg font-bold text-slate-900 tabular-nums" data-testid="delivered">{usable ? n.delivered.toLocaleString('en-PK') : unavailable}</p>
              </div>
              <div className="rounded-xl bg-slate-50 p-3">
                <p className="text-slate-500">Estimated Meta charge</p>
                <p className="text-lg font-bold text-slate-900" data-testid="estimate">{!usable ? 'Unavailable' : estimate ? (estimate.startsWith('<') ? estimate : `≈ ${estimate}`) : n.billable > 0 ? 'Not priced yet' : mode === 'complete' ? 'None' : 'None observed'}</p>
                <p className="text-slate-500">{mode === 'complete' && n.estimated_complete ? 'Estimate' : 'Estimate — incomplete'}</p>
              </div>
            </div>
            {usable && undetermined > 0 && <p className="text-xs text-amber-800">{undetermined} delivered message{undetermined === 1 ? '' : 's'} without clear pricing from Meta (not counted as free or billable).</p>}
            {mode === 'complete' && allowance && !allowance.evidence_complete && <p className="text-xs text-amber-800">The count for this month is based on incomplete delivery reports.</p>}
            <details className="rounded-xl border border-slate-200 p-3 text-xs text-slate-700">
              <summary className="cursor-pointer text-sm font-semibold text-slate-900">Details</summary>
              <div className="space-y-2 pt-2">
                <p>Billable by Meta: <strong className="text-slate-900" data-testid="billable">{usable ? n.billable.toLocaleString('en-PK') : 'Unavailable'}</strong></p>
                {usable && Object.keys(n.delivered_by_category ?? {}).length > 0 && (
                  <div>
                    <p className="font-medium text-slate-800">Delivered by kind</p>
                    <ul className="space-y-0.5" aria-label="Delivered messages by category" data-testid="delivered-by-category">
                      {Object.entries(n.delivered_by_category).map(([category, count]) => (
                        <li key={category}>{CATEGORY[category] ?? category}: {count.toLocaleString('en-PK')}</li>
                      ))}
                    </ul>
                  </div>
                )}
                {usable && Object.keys(n.billable_by_category).length > 0 && (
                  <ul className="space-y-0.5" aria-label="Billable messages by category">
                    {Object.entries(n.billable_by_category).map(([category, count]) => (
                      <li key={category}>{CATEGORY[category] ?? category}: {count.toLocaleString('en-PK')} billable</li>
                    ))}
                  </ul>
                )}
                <p className="text-[11px] text-slate-500">
                  {n.meta_bills === 'you_directly'
                    ? 'OrderPilot has this number recorded as billed to you by Meta. This is not verified against your Meta account. OrderPilot does not charge you for these messages.'
                    : n.meta_bills === 'orderpilot'
                      ? 'OrderPilot has this number recorded as billed to OrderPilot by Meta. No WhatsApp charge is passed on to your wallet.'
                      : 'Who Meta bills for this number is not confirmed yet. Nothing is charged to your wallet.'}
                </p>
              </div>
            </details>
          </Card>
        );
      })}

      <Card className="p-4 sm:p-5 space-y-3" data-testid="meta-billing-card">
        <h3 className="text-sm font-semibold text-slate-900">Paying Meta for WhatsApp messages</h3>
        <p className="text-xs leading-5 text-slate-700">
          Where they apply, WhatsApp message charges are paid to <strong>Meta</strong> with a payment method on your Meta Messaging account. They are not paid from your OrderPilot wallet, and your wallet is used only for OrderPilot commission.
        </p>
        {verifiedDirect ? (
          <div className="space-y-2" data-testid="meta-billing-verified">
            <a
              href={META_BILLING_HUB_URL} target="_blank" rel="noopener noreferrer" data-testid="open-meta-billing"
              className="inline-flex items-center gap-2 min-h-10 rounded-lg bg-[#16A34A] hover:bg-[#15803D] text-white text-sm font-semibold px-4 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-emerald-500/40"
            >
              Open Meta Billing <ExternalLink className="w-4 h-4" aria-hidden="true" />
            </a>
            <p className="text-xs leading-5 text-slate-600">
              This opens Meta&apos;s website. Choose the correct Messaging account there and enter payment details only on Meta. Opening the link does not add a card or change who is billed, and OrderPilot cannot see whether a payment method is set up.
            </p>
          </div>
        ) : (
          <p className="text-xs leading-5 rounded-xl border border-slate-200 bg-slate-50 text-slate-700 p-3" data-testid="meta-billing-unverified">
            OrderPilot cannot yet confirm which Meta account is billed for your WhatsApp numbers, so no payment link is offered here. You can manage Messaging-account billing in your own Meta Business Suite. OrderPilot never asks for your card details and cannot see whether a payment method is set up.
          </p>
        )}
      </Card>
    </div>
  );
}
