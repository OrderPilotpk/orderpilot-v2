import { useEffect, useRef, useState } from 'react';
import { useQuery } from '@tanstack/react-query';
import { AlertTriangle, CalendarClock, CheckCircle2, Info, Loader2, PauseCircle, Percent, RefreshCw } from 'lucide-react';
import { Button } from '../../../components/ui/button';
import { Card } from '../../../components/ui/card';
import { useWorkspaceStore } from '../../../store/workspace.store';
import { BILLING_SUMMARY_STALE_MS, billingSummaryApi, billingSummaryKey, type BillingSummary } from '../api/billingSummaryApi';
import { formatPkrMinor } from '../api/walletBillingApi';
import { utcMonthKey } from '../api/whatsappUsageApi';
import { useCurrentWhatsAppUsage } from './BillingWhatsAppUsage';
import {
  accessView, aiOrdersView, clockOffsetMs, commissionSentence, formatInZone, formatRate, formatRemaining, headlineStatus,
  monthLabel, remainingMs, trialView, type Tone,
} from '../../../lib/billingDisplay';

const TONE: Record<Tone, string> = {
  ok: 'border-emerald-200 bg-emerald-50/50 text-emerald-900',
  info: 'border-sky-200 bg-sky-50/60 text-sky-900',
  warn: 'border-amber-300 bg-amber-50 text-amber-900',
  danger: 'border-rose-300 bg-rose-50 text-rose-900',
  neutral: 'border-slate-200 bg-white text-slate-800',
};

const PILL: Record<Tone, string> = {
  ok: 'bg-emerald-100 text-emerald-800',
  info: 'bg-sky-100 text-sky-800',
  warn: 'bg-amber-100 text-amber-900',
  danger: 'bg-rose-100 text-rose-800',
  neutral: 'bg-slate-100 text-slate-700',
};

export type BillingSection = 'overview' | 'transactions' | 'whatsapp' | 'features';

/** Re-renders every `intervalMs` so countdowns move; never used to decide anything. */
function useNow(intervalMs: number): number {
  const [now, setNow] = useState(() => Date.now());
  useEffect(() => {
    const id = window.setInterval(() => setNow(Date.now()), intervalMs);
    return () => window.clearInterval(id);
  }, [intervalMs]);
  return now;
}

// Kept here too for existing imports; the definitions live with the API client.
export { BILLING_SUMMARY_STALE_MS, billingSummaryKey };

function Figure({ label, value, testId, action }: { label: string; value: string; testId: string; action?: React.ReactNode }) {
  return (
    <div className="rounded-xl border border-slate-200 bg-white p-3 space-y-1 min-w-0">
      <p className="text-[11px] uppercase tracking-wide text-slate-500">{label}</p>
      <p className="text-base font-bold text-slate-900 truncate" data-testid={testId}>{value}</p>
      {action}
    </div>
  );
}

/**
 * Phase 8 — Overview (plan §9.1 top summary and section 1): status, available balance, commission rate, this month's settled
 * commissions, WhatsApp free allowance, premium features; then trial, new WhatsApp AI orders, online ordering (grace / paused)
 * and the commission terms. It only DISPLAYS /billing/summary (and the WhatsApp usage report): Laravel enforces every decision,
 * and an unreadable snapshot hides this panel without touching the wallet below or granting anything.
 */
export function PaygBillingOverview({ onAddFunds, canAddFunds, isOwner, onSection }: {
  onAddFunds: () => void; canAddFunds: boolean; isOwner: boolean; onSection: (section: BillingSection) => void;
}) {
  const workspaceId = useWorkspaceStore((s) => s.currentWorkspace.id);
  const summary = useQuery({ queryKey: billingSummaryKey(workspaceId), queryFn: billingSummaryApi.get, enabled: Boolean(workspaceId), staleTime: BILLING_SUMMARY_STALE_MS });
  // The SERVER's current UTC billing month (never the device clock), re-read when the server clock passes its end.
  const usage = useCurrentWhatsAppUsage(workspaceId);
  const now = useNow(30_000);
  const refetchedFor = useRef<string | null>(null);
  const commissionRef = useRef<HTMLDivElement | null>(null);

  const data = summary.data;

  // The shell banner reads /workspace, loaded once per session. A newer snapshot (for example after a verified top-up) is
  // applied to it, but only if the same restaurant is still open — a late answer never lands on another restaurant.
  useEffect(() => {
    if (!data || !workspaceId) return;
    const store = useWorkspaceStore.getState();
    if (store.currentWorkspace.id === workspaceId && data.commercial_access && typeof data.commercial_access.enforced === 'boolean') {
      store.setWorkspace({ commercialAccess: data.commercial_access });
    }
  }, [data, workspaceId]);

  const offset = data ? clockOffsetMs(data.server_time, summary.dataUpdatedAt) : 0;
  const trial = data ? trialView(data, offset, now) : null;
  const access = data ? accessView(data.commercial_access, data.timezone) : null;
  const graceLeft = access?.state === 'grace' ? remainingMs(access.deadlineIso, offset, now) : null;

  // A server deadline passed while this screen was open: re-read once per deadline, so the state follows the server.
  const passedDeadline = trial?.stale ? `trial:${data?.trial.ends_at}` : graceLeft !== null && graceLeft <= 0 ? `grace:${access?.deadlineIso}` : null;
  useEffect(() => {
    if (passedDeadline && refetchedFor.current !== passedDeadline) {
      refetchedFor.current = passedDeadline;
      void summary.refetch();
    }
  }, [passedDeadline, summary]);

  if (summary.isLoading) {
    return (
      <Card className="p-4 rounded-2xl border border-slate-200 bg-white flex items-center gap-2 text-sm text-slate-500" data-testid="billing-overview-loading">
        <Loader2 className="w-4 h-4 animate-spin" aria-hidden="true" /> Loading your billing status…
      </Card>
    );
  }
  if (summary.isError || !data) {
    return (
      <Card className="p-4 rounded-2xl border border-slate-200 bg-white space-y-2" role="status" data-testid="billing-overview-error">
        <p className="text-sm text-slate-700">Your trial and ordering status could not be loaded. Your wallet below is not affected.</p>
        <Button variant="outline" size="sm" onClick={() => summary.refetch()}>Retry status</Button>
      </Card>
    );
  }
  if (data.billing_model !== 'payg' || !trial) return null;

  const ai = aiOrdersView(data);
  const headline = headlineStatus(data, offset, now);
  const showTopUp = ai.topUp || Boolean(access);
  const commission = data.commission ?? null;
  // The rate the owner will pay on PAID orders. During the trial ONLY the terms from its end can say that: the trial's own
  // version is 0% and must never be shown as the paid rate.
  const trialActive = data.trial.state === 'active';
  const paidTerms = trialActive ? (commission?.after_trial ?? null) : (commission?.current ?? null);
  const activeAddons = data.addon_periods.filter((p) => p.active).length;
  const numbers = usage.data?.numbers ?? [];
  const usageMonthKey = usage.data ? utcMonthKey(usage.data.period.start) : null;
  const allowance = numbers.length === 1 && usageMonthKey ? numbers[0].free_service_allowance[usageMonthKey] : undefined;
  const whatsappValue = usage.isError ? 'Not available' : !usage.data ? '…'
    : numbers.length === 0 ? 'No Meta usage' : allowance ? `${allowance.allowance_used.toLocaleString('en-PK')} / ${allowance.allowance_limit.toLocaleString('en-PK')} free`
      : `${numbers.length} numbers`;

  return (
    <section className="space-y-3" aria-label="Billing overview" data-testid="billing-overview">
      <div className="flex flex-wrap items-center justify-between gap-2">
        <span className={`text-xs font-semibold px-2.5 py-1 rounded-full ${PILL[headline.tone]}`} data-testid="billing-headline">{headline.label}</span>
        <div className="flex items-center gap-2">
          <p className="text-xs text-slate-500" data-testid="billing-overview-as-of">As of {formatInZone(data.server_time, data.timezone)}</p>
          <Button variant="outline" size="sm" onClick={() => summary.refetch()} disabled={summary.isFetching} aria-label="Refresh billing status">
            <RefreshCw className={`w-3.5 h-3.5 mr-1.5 ${summary.isFetching ? 'animate-spin' : ''}`} aria-hidden="true" /> Refresh status
          </Button>
        </div>
      </div>

      <div className="grid grid-cols-2 lg:grid-cols-5 gap-2" data-testid="billing-summary-strip">
        <Figure
          label="Available balance" testId="strip-available" value={data.wallet ? formatPkrMinor(data.wallet.available_minor) : '—'}
          action={isOwner ? <Button size="sm" variant="outline" onClick={onAddFunds} disabled={!canAddFunds}>Add money</Button> : undefined}
        />
        <Figure
          label={trialActive ? 'Commission after your trial' : 'Commission on AI orders'} testId="strip-rate"
          value={paidTerms ? formatRate(paidTerms.rate_basis_points) : trialActive ? 'Paid rate unavailable' : 'Not available'}
          action={<button type="button" className="text-xs font-medium text-[#16A34A] hover:underline" onClick={() => commissionRef.current?.scrollIntoView?.({ behavior: 'smooth', block: 'start' })}>How it works</button>}
        />
        <Figure label={commission ? `Commissions — ${monthLabel(commission.this_month.period_start, commission.this_month.timezone)}` : 'Commissions this month'} testId="strip-month" value={commission ? formatPkrMinor(commission.this_month.net_minor) : '—'} />
        <Figure
          label="WhatsApp service messages" testId="strip-whatsapp" value={whatsappValue}
          action={<button type="button" className="text-xs font-medium text-[#16A34A] hover:underline" onClick={() => onSection('whatsapp')}>See usage</button>}
        />
        <Figure
          label="Premium features" testId="strip-features" value={activeAddons > 0 ? `${activeAddons} active` : 'None bought'}
          action={<button type="button" className="text-xs font-medium text-[#16A34A] hover:underline" onClick={() => onSection('features')}>Explore features</button>}
        />
      </div>

      {access && (
        <Card className={`p-4 rounded-2xl border space-y-2 ${TONE[access.tone]}`} role="status" data-testid="commercial-access" data-state={access.state}>
          <p className="text-sm font-semibold flex items-center gap-2">
            {access.state === 'paused' ? <PauseCircle className="w-4 h-4 shrink-0" aria-hidden="true" /> : <AlertTriangle className="w-4 h-4 shrink-0" aria-hidden="true" />}
            {access.title}
          </p>
          <p className="text-xs leading-5">{access.detail}</p>
          {access.state === 'grace' && graceLeft !== null && (
            <p className="text-xs font-semibold" data-testid="grace-countdown" aria-live="off">
              {graceLeft > 0 ? `Time left: ${formatRemaining(graceLeft)}` : 'The deadline has passed — checking the latest status…'}
            </p>
          )}
          <ul className="flex flex-wrap gap-2 pt-1" aria-label="Online ordering channels">
            {access.channels.map((c) => (
              <li key={c.key} className={`text-[11px] font-medium px-2 py-0.5 rounded-full ${c.open ? PILL.ok : PILL.danger}`} data-testid={`channel-${c.key}`}>
                {c.label}: {c.open ? 'open' : 'paused'}
              </li>
            ))}
          </ul>
        </Card>
      )}

      <div className="grid grid-cols-1 md:grid-cols-2 gap-3">
        <Card className={`p-4 rounded-2xl border space-y-1.5 ${TONE[trial.kind === 'active' ? 'info' : 'neutral']}`} data-testid="trial-status" data-kind={trial.kind}>
          <p className="text-sm font-semibold flex items-center gap-2"><CalendarClock className="w-4 h-4 shrink-0" aria-hidden="true" /> {trial.title}</p>
          <p className="text-xs leading-5">{trial.detail}</p>
          {trial.stale && <p className="text-xs text-slate-500">Updating…</p>}
        </Card>

        <Card className={`p-4 rounded-2xl border space-y-2 ${TONE[ai.tone]}`} data-testid="ai-orders-status" data-tone={ai.tone}>
          <p className="text-sm font-semibold flex items-center gap-2">
            {ai.tone === 'ok' ? <CheckCircle2 className="w-4 h-4 shrink-0" aria-hidden="true" /> : <Info className="w-4 h-4 shrink-0" aria-hidden="true" />}
            {ai.title}
          </p>
          <p className="text-xs leading-5">{ai.detail}</p>
          {showTopUp && data.wallet && (
            <p className="text-xs">Available now: <strong data-testid="overview-available">{formatPkrMinor(data.wallet.available_minor)}</strong></p>
          )}
          {showTopUp && (
            isOwner ? (
              <Button size="sm" onClick={onAddFunds} disabled={!canAddFunds} data-testid="overview-add-funds">Add funds</Button>
            ) : (
              <p className="text-xs font-medium" data-testid="overview-owner-only">Only the restaurant owner can add funds.</p>
            )
          )}
        </Card>
      </div>

      <div ref={commissionRef}>
        <CommissionCard data={data} />
      </div>
    </section>
  );
}

/** The commission terms in force (from the version a new order would pin) and this month's settled commissions. */
function CommissionCard({ data }: { data: BillingSummary }) {
  const commission = data.commission ?? null;
  if (!commission) return null;
  const month = commission.this_month;
  const trialEnd = formatInZone(data.trial.ends_at, data.timezone);
  const trialActive = data.trial.state === 'active';

  return (
    <Card className="p-4 sm:p-5 rounded-2xl border border-slate-200 bg-white space-y-3" data-testid="commission-card">
      <p className="text-sm font-semibold text-slate-900 flex items-center gap-2"><Percent className="w-4 h-4 text-[#16A34A]" aria-hidden="true" /> How your commission works</p>
      {trialActive ? (
        <div className="text-xs leading-5 text-slate-700 space-y-1" data-testid="commission-terms">
          <p data-testid="commission-trial">Free trial: no commission is charged on orders placed before {trialEnd}.</p>
          {commission.after_trial ? (
            <p>From then: {commissionSentence(commission.after_trial, formatPkrMinor)}</p>
          ) : (
            <p className="text-amber-900" role="status" data-testid="commission-paid-unavailable">
              Paid rate unavailable: your commission terms for orders placed from {trialEnd} could not be read right now. Please contact OrderPilot support. No rate is shown rather than a guessed one.
            </p>
          )}
        </div>
      ) : commission.current ? (
        <p className="text-xs leading-5 text-slate-700" data-testid="commission-terms">{commissionSentence(commission.current, formatPkrMinor)}</p>
      ) : (
        <p className="text-xs leading-5 text-amber-900" role="status" data-testid="commission-terms-unavailable">Your commission terms could not be read right now. Please contact OrderPilot support. No rate is shown rather than a guessed one.</p>
      )}
      <p className="text-[11px] text-slate-500">Only completed WhatsApp AI orders are charged; table QR and web orders are not. Each order keeps the rate in force when it was placed. Commission is paid from your wallet when the order is completed.</p>

      <div className="rounded-xl border border-slate-100 bg-slate-50 p-3 space-y-1.5" data-testid="commission-month">
        <p className="text-xs font-semibold text-slate-800">{monthLabel(month.period_start, month.timezone)}</p>
        <dl className="grid grid-cols-3 gap-2 text-xs">
          <div><dt className="text-slate-500">Charged</dt><dd className="font-semibold text-slate-900" data-testid="month-gross">{formatPkrMinor(month.gross_minor)}</dd><dd className="text-slate-500">{month.charged_orders} order{month.charged_orders === 1 ? '' : 's'}</dd></div>
          <div><dt className="text-slate-500">Refunded</dt><dd className="font-semibold text-slate-900" data-testid="month-refunded">{formatPkrMinor(month.refunded_minor)}</dd><dd className="text-slate-500">{month.refunds} refund{month.refunds === 1 ? '' : 's'}</dd></div>
          <div><dt className="text-slate-500">Net</dt><dd className="font-semibold text-slate-900" data-testid="month-net">{formatPkrMinor(month.net_minor)}</dd></div>
        </dl>
        <p className="text-[11px] text-slate-500">Calendar month in your restaurant&apos;s time zone. A refund counts in the month it was given.</p>
      </div>
    </Card>
  );
}
