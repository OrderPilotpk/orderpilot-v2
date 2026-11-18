import { useEffect, useRef, useState } from 'react';
import { useQuery } from '@tanstack/react-query';
import { AlertTriangle, CalendarClock, CheckCircle2, Info, Loader2, PauseCircle, Percent } from 'lucide-react';
import { Button } from '../../../components/ui/button';
import { Card } from '../../../components/ui/card';
import { useWorkspaceStore } from '../../../store/workspace.store';
import { BILLING_SUMMARY_STALE_MS, billingSummaryApi, billingSummaryKey, type BillingSummary } from '../api/billingSummaryApi';
import { formatPkrMinor } from '../api/walletBillingApi';
import {
  accessView, aiOrdersView, clockOffsetMs, commissionSentence, formatInZone, formatRate, formatRemaining, monthLabel,
  remainingMs, trialView, type Tone,
} from '../../../lib/billingDisplay';

const TONE: Record<Tone, string> = {
  ok: 'border-emerald-200 bg-emerald-50/50 text-emerald-900',
  info: 'border-sky-200 bg-sky-50/60 text-sky-900',
  warn: 'border-amber-300 bg-amber-50 text-amber-900',
  danger: 'border-rose-300 bg-rose-50 text-rose-900',
  neutral: 'border-slate-200 bg-white text-slate-800',
};

/** The hub's secondary views. The main page has none of these; they are separate pages reached by a link, with a way back. */
export type BillingSection = 'overview' | 'transactions' | 'whatsapp' | 'features';

// Kept here too for existing imports; the definitions live with the API client.
export { BILLING_SUMMARY_STALE_MS, billingSummaryKey };

/** Re-renders every `intervalMs` so countdowns move; never used to decide anything. */
function useNow(intervalMs: number): number {
  const [now, setNow] = useState(() => Date.now());
  useEffect(() => {
    const id = window.setInterval(() => setNow(Date.now()), intervalMs);
    return () => window.clearInterval(id);
  }, [intervalMs]);
  return now;
}

/** The /billing/summary snapshot (shared cache), with the server-clock offset and a once-per-deadline refresh when a server deadline passes. */
function useBillingSnapshot(watchDeadlines = true) {
  const workspaceId = useWorkspaceStore((s) => s.currentWorkspace.id);
  const summary = useQuery({ queryKey: billingSummaryKey(workspaceId), queryFn: billingSummaryApi.get, enabled: Boolean(workspaceId), staleTime: BILLING_SUMMARY_STALE_MS });
  const now = useNow(30_000);
  const refetchedFor = useRef<string | null>(null);
  const data = summary.data;

  // The shell banner reads /workspace, loaded once per session. A newer snapshot (for example after a verified top-up) is applied to
  // it, but only if the same restaurant is still open: a late answer never lands on another restaurant.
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
  const passedDeadline = !watchDeadlines ? null : trial?.stale ? `trial:${data?.trial.ends_at}` : graceLeft !== null && graceLeft <= 0 ? `grace:${access?.deadlineIso}` : null;
  useEffect(() => {
    if (passedDeadline && refetchedFor.current !== passedDeadline) {
      refetchedFor.current = passedDeadline;
      void summary.refetch();
    }
  }, [passedDeadline, summary]);

  return { summary, data, trial, access, graceLeft };
}

/**
 * A. Free trial / account status. Only what the server's /billing/summary says: the exact trial expiry and the time left while the
 * trial runs; afterwards the real PAYG state, with an actionable card only when something needs attention (paused or grace access,
 * paused AI orders, unavailable pricing). Active billing notices follow; an empty notices list shows nothing.
 */
export function AccountStatusSection({ onAddFunds, canAddFunds, isOwner }: { onAddFunds: () => void; canAddFunds: boolean; isOwner: boolean }) {
  const { summary, data, trial, access, graceLeft } = useBillingSnapshot();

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
  const trialActive = trial.kind === 'active';
  // An AI-orders card only when it needs attention: a healthy "orders are on" state is not repeated here.
  const aiNeedsAttention = ai.tone !== 'ok';

  return (
    <section className="space-y-3" aria-label="Account status" data-testid="billing-status">
      <Card className={`p-4 sm:p-5 rounded-2xl border space-y-2 ${TONE[trialActive ? 'info' : 'neutral']}`} data-testid="trial-status" data-kind={trial.kind}>
        <p className="text-base font-semibold flex items-center gap-2"><CalendarClock className="w-4 h-4 shrink-0" aria-hidden="true" /> {trial.title}</p>
        <p className="text-sm leading-6">{trial.detail}</p>
        {trialActive && (
          <ul className="text-xs leading-5 list-disc pl-5 space-y-0.5" data-testid="trial-promises">
            <li>Orders placed during the trial have zero OrderPilot commission.</li>
            <li>Money you add to your wallet during the trial stays saved and is used only after the trial ends.</li>
          </ul>
        )}
        {trial.stale && <p className="text-xs text-slate-500">Updating…</p>}
      </Card>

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
              <li key={c.key} className={`text-[11px] font-medium px-2 py-0.5 rounded-full ${c.open ? 'bg-emerald-100 text-emerald-800' : 'bg-rose-100 text-rose-800'}`} data-testid={`channel-${c.key}`}>
                {c.label}: {c.open ? 'open' : 'paused'}
              </li>
            ))}
          </ul>
        </Card>
      )}

      {aiNeedsAttention && (
        <Card className={`p-4 rounded-2xl border space-y-2 ${TONE[ai.tone]}`} data-testid="ai-orders-status" data-tone={ai.tone}>
          <p className="text-sm font-semibold flex items-center gap-2"><Info className="w-4 h-4 shrink-0" aria-hidden="true" /> {ai.title}</p>
          <p className="text-xs leading-5">{ai.detail}</p>
          {ai.topUp && (
            isOwner ? (
              <Button size="sm" onClick={onAddFunds} disabled={!canAddFunds} data-testid="overview-add-funds">Add money</Button>
            ) : (
              <p className="text-xs font-medium" data-testid="overview-owner-only">Only the restaurant owner can add money.</p>
            )
          )}
        </Card>
      )}
      {!aiNeedsAttention && trial.kind !== 'active' && (
        <p className="text-xs text-emerald-800 flex items-center gap-1.5" data-testid="ai-orders-status" data-tone="ok">
          <CheckCircle2 className="w-3.5 h-3.5 shrink-0" aria-hidden="true" /> {ai.title}
        </p>
      )}

    </section>
  );
}

/**
 * C. Your charges: trial commission zero, the post-trial commission the server reports (never a guessed rate), and a short
 * "which orders are charged". The technical detail (how each order's rate is pinned, when it is held and paid, this month's totals) sits
 * behind an expandable "How charges work".
 */
export function ChargesSection() {
  const { summary, data } = useBillingSnapshot(false);   // the status section already watches the server deadlines
  if (summary.isLoading || summary.isError || !data || data.billing_model !== 'payg') return null;

  const commission = data.commission ?? null;
  const trialActive = data.trial.state === 'active';
  const trialEnd = formatInZone(data.trial.ends_at, data.timezone);
  const terms = trialActive ? (commission?.after_trial ?? null) : (commission?.current ?? null);
  const month = commission?.this_month ?? null;

  return (
    <Card className="p-4 sm:p-5 rounded-2xl border border-slate-200 bg-white space-y-3" data-testid="commission-card" aria-label="Your charges">
      <p className="text-base font-semibold text-slate-900 flex items-center gap-2"><Percent className="w-4 h-4 text-[#16A34A]" aria-hidden="true" /> Your charges</p>

      <dl className="grid grid-cols-1 sm:grid-cols-2 gap-3" data-testid="commission-terms">
        {trialActive && (
          <div className="rounded-xl border border-slate-100 bg-slate-50 p-3">
            <dt className="text-[11px] uppercase tracking-wide text-slate-500">During your free trial</dt>
            <dd className="text-lg font-bold text-slate-900" data-testid="commission-trial-rate">0% — no commission</dd>
            <dd className="text-xs text-slate-600" data-testid="commission-trial">On orders placed before {trialEnd}.</dd>
          </div>
        )}
        <div className="rounded-xl border border-slate-100 bg-slate-50 p-3">
          <dt className="text-[11px] uppercase tracking-wide text-slate-500">{trialActive ? 'After your trial' : 'Commission on WhatsApp AI orders'}</dt>
          {terms ? (
            <>
              <dd className="text-lg font-bold text-slate-900" data-testid="commission-rate">{formatRate(terms.rate_basis_points)}</dd>
              <dd className="text-xs text-slate-600" data-testid="commission-limits">
                {[
                  terms.minimum_fee_minor !== null && terms.minimum_fee_minor > 0 ? `at least ${formatPkrMinor(terms.minimum_fee_minor)} per order` : null,
                  terms.maximum_fee_minor !== null ? `at most ${formatPkrMinor(terms.maximum_fee_minor)} per order (cap)` : null,
                ].filter(Boolean).join(', ') || 'No minimum or cap per order.'}
              </dd>
            </>
          ) : (
            <dd className="text-xs leading-5 text-amber-900" role="status" data-testid={trialActive ? 'commission-paid-unavailable' : 'commission-terms-unavailable'}>
              Your commission rate could not be read right now. Please contact OrderPilot support. No rate is shown rather than a guessed one.
            </dd>
          )}
        </div>
      </dl>

      <p className="text-xs leading-5 text-slate-700" data-testid="commission-who">
        Only completed WhatsApp AI orders are charged. Table QR and web orders are free.
      </p>

      <details className="rounded-xl border border-slate-200 p-3 text-xs text-slate-700" data-testid="how-charges-work">
        <summary className="cursor-pointer font-semibold text-slate-900">How charges work</summary>
        <div className="space-y-2 pt-2 leading-5">
          {terms && <p data-testid="commission-sentence">{commissionSentence(terms, formatPkrMinor)}</p>}
          <p>Each order keeps the rate in force when it was placed. The commission is held from your wallet while the order is open, paid when the order is completed, and released if it is cancelled.</p>
          {month && (
            <div className="rounded-lg bg-slate-50 border border-slate-100 p-2.5 space-y-1.5" data-testid="commission-month">
              <p className="font-semibold text-slate-800">{monthLabel(month.period_start, month.timezone)}</p>
              <dl className="grid grid-cols-3 gap-2">
                <div><dt className="text-slate-500">Charged</dt><dd className="font-semibold text-slate-900" data-testid="month-gross">{formatPkrMinor(month.gross_minor)}</dd><dd className="text-slate-500">{month.charged_orders} order{month.charged_orders === 1 ? '' : 's'}</dd></div>
                <div><dt className="text-slate-500">Refunded</dt><dd className="font-semibold text-slate-900" data-testid="month-refunded">{formatPkrMinor(month.refunded_minor)}</dd><dd className="text-slate-500">{month.refunds} refund{month.refunds === 1 ? '' : 's'}</dd></div>
                <div><dt className="text-slate-500">Net</dt><dd className="font-semibold text-slate-900" data-testid="month-net">{formatPkrMinor(month.net_minor)}</dd></div>
              </dl>
              <p className="text-[11px] text-slate-500">Calendar month in your restaurant&apos;s time zone. A refund counts in the month it was given.</p>
            </div>
          )}
        </div>
      </details>
    </Card>
  );
}

export type { BillingSummary };
