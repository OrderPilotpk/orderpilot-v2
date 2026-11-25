import { useEffect, useRef, useState } from 'react';
import { useQuery } from '@tanstack/react-query';
import { AlertTriangle, CalendarClock, CheckCircle2, Info, Loader2, PauseCircle, Percent, ShieldCheck } from 'lucide-react';
import { Button } from '../../../components/ui/button';
import { Card } from '../../../components/ui/card';
import { useWorkspaceStore } from '../../../store/workspace.store';
import { BILLING_SUMMARY_STALE_MS, billingSummaryApi, billingSummaryKey, type BillingSummary } from '../api/billingSummaryApi';
import { formatPkrMinor } from '../api/walletBillingApi';
import { CommissionChannelsInfo } from './CommissionChannelsInfo';
import {
  accessView, aiOrdersView, clockOffsetMs, commissionBasis, commissionSentence, formatInZone, formatRate, formatRemaining, monthLabel,
  remainingMs, trialView, type Tone,
} from '../../../lib/billingDisplay';

const TONE: Record<Tone, string> = {
  ok: 'border-accent/30 bg-accent-soft/50 text-accent-strong',
  info: 'border-line bg-counter/60 text-ink',
  warn: 'border-warning/30 bg-warning-soft text-warning',
  danger: 'border-danger/30 bg-danger-soft text-danger',
  neutral: 'border-line bg-paper text-ink',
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
export function useBillingSnapshot(watchDeadlines = true) {
  const workspaceId = useWorkspaceStore((s) => s.currentWorkspace.id);
  const summary = useQuery({ queryKey: billingSummaryKey(workspaceId), queryFn: billingSummaryApi.get, enabled: Boolean(workspaceId), staleTime: BILLING_SUMMARY_STALE_MS });
  const now = useNow(30_000);
  const refetchedFor = useRef<string | null>(null);
  const data = summary.data;

  // The shell banner reads /workspace, loaded once per session. A newer snapshot (for example after a verified top-up) is applied to
  // it, but only if the same restaurant is still open: a late answer never lands on another restaurant.
  useEffect(() => {
    if (!watchDeadlines || !data || !workspaceId) return;
    const store = useWorkspaceStore.getState();
    if (store.currentWorkspace.id === workspaceId && data.commercial_access && typeof data.commercial_access.enforced === 'boolean') {
      store.setWorkspace({ commercialAccess: data.commercial_access });
    }
  }, [watchDeadlines, data, workspaceId]);

  const offset = data ? clockOffsetMs(data.server_time, summary.dataUpdatedAt) : 0;
  const trial = data ? trialView(data, offset, now) : null;
  const access = data ? accessView(data.commercial_access, data.timezone) : null;
  const graceLeft = access?.state === 'grace' ? remainingMs(access.deadlineIso, offset, now) : null;
  const trialLeft = data ? remainingMs(data.trial.ends_at, offset, now) : null;
  const passedDeadline = !watchDeadlines ? null : trial?.stale ? `trial:${data?.trial.ends_at}` : graceLeft !== null && graceLeft <= 0 ? `grace:${access?.deadlineIso}` : null;
  useEffect(() => {
    if (passedDeadline && refetchedFor.current !== passedDeadline) {
      refetchedFor.current = passedDeadline;
      void summary.refetch();
    }
  }, [passedDeadline, summary]);

  return { summary, data, trial, access, graceLeft, trialLeft };
}

/** Where the terms in force come from, in words. A restaurant-specific price is stated as such; nothing is guessed for other sources. */
function termsSourceNote(source: string): string | null {
  if (source === 'payg_override') return 'These terms were set specifically for your restaurant by OrderPilot.';
  if (source === 'payg_global') return 'These are OrderPilot\'s standard pay-as-you-go terms.';
  return null;
}

/**
 * Free trial / account status, as ONE compact card. During the trial: days left, the exact end date, a progress bar (only when the
 * server gave both dates) and a single sentence about commission. After the trial it becomes a plain "pay-as-you-go" status instead of
 * an expired promotion. Everything comes from the server's /billing/summary.
 */
export function TrialCard() {
  const { summary, data, trial, trialLeft } = useBillingSnapshot();

  if (summary.isLoading) {
    return (
      <Card className="p-5 sm:p-6 flex items-center gap-2 text-sm text-ink-muted h-full" data-testid="billing-overview-loading">
        <Loader2 className="w-4 h-4 animate-spin" aria-hidden="true" /> Loading your billing status…
      </Card>
    );
  }
  if (summary.isError || !data) {
    return (
      <Card className="p-5 sm:p-6 space-y-2 h-full" role="status" data-testid="billing-overview-error">
        <p className="text-sm text-ink">Your trial and ordering status could not be loaded. Your wallet is not affected.</p>
        <Button variant="outline" size="sm" onClick={() => summary.refetch()}>Retry status</Button>
      </Card>
    );
  }
  if (data.billing_model !== 'payg' || !trial) return null;

  const active = trial.kind === 'active' && trialLeft !== null && trialLeft > 0;
  const end = formatInZone(data.trial.ends_at, data.timezone);
  const startMs = data.trial.started_at ? Date.parse(data.trial.started_at) : NaN;
  const endMs = data.trial.ends_at ? Date.parse(data.trial.ends_at) : NaN;
  const total = endMs - startMs;
  const progress = active && Number.isFinite(total) && total > 0 && trialLeft !== null ? Math.min(100, Math.max(0, Math.round((1 - trialLeft / total) * 100))) : null;
  const ai = aiOrdersView(data);
  // Day X of N, from the server's own two dates and the server-adjusted time left (display only; nothing is decided from it).
  const trialDays = Number.isFinite(total) && total > 0 ? Math.max(1, Math.round(total / 86_400_000)) : 0;
  const trialDay = progress !== null && trialLeft !== null && trialDays > 0 ? Math.min(trialDays, Math.max(1, Math.floor((total - trialLeft) / 86_400_000) + 1)) : 0;

  return (
    <Card className="p-5 sm:p-6 h-full flex flex-col gap-4" data-testid="trial-status" data-kind={trial.kind}>
      <div className="flex items-center justify-between gap-2">
        <h2 className="text-sm font-semibold text-ink-muted flex items-center gap-2">
          <span className={`rounded-xl border p-2 ${active ? 'bg-counter text-ink-muted border-line/70' : 'bg-accent-soft text-accent border-accent/30'}`} aria-hidden="true">
            {active ? <CalendarClock className="w-4 h-4" /> : <ShieldCheck className="w-4 h-4" />}
          </span>
          {active ? 'Free trial' : 'Pay-as-you-go'}
        </h2>
        {active && <span className="text-[11px] font-semibold px-2.5 py-1 rounded-full bg-counter text-ink">Active</span>}
      </div>

      {active ? (
        <>
          <div>
            <p className="text-3xl font-bold tracking-tight text-ink" data-testid="trial-left">{formatRemaining(trialLeft!)} left</p>
            <p className="text-sm text-ink-muted">Ends {end}</p>
          </div>
          {progress !== null && (
            <div className="space-y-1.5">
              <div className="h-2 w-full rounded-full bg-counter overflow-hidden" role="progressbar" aria-label="Free trial progress" aria-valuemin={0} aria-valuemax={100} aria-valuenow={progress}>
                <div className="h-full rounded-full bg-ink-muted" style={{ width: `${Math.max(progress, 2)}%` }} />
              </div>
              <p className="flex justify-between text-[11px] text-ink-muted" data-testid="trial-day">
                <span>Day {trialDay} of {trialDays}</span><span>{progress}% of your trial used</span>
              </p>
            </div>
          )}
          <p className="text-sm text-ink rounded-xl bg-counter border border-line p-3 mt-auto" data-testid="trial-promise">No commission is charged on orders placed during your free trial.</p>
        </>
      ) : (
        <>
          <div>
            <p className="text-lg font-semibold text-ink">{trial.kind === 'ended' ? 'Your free trial has ended' : 'No free trial on this account'}</p>
            <p className="text-sm text-ink-muted" data-testid="trial-detail">{trial.kind === 'ended' ? `Ended ${end}` : trial.detail}</p>
          </div>
          <ul className="divide-y divide-line text-sm mt-auto" data-testid="payg-status-rows">
            <li className="flex items-center justify-between gap-3 py-2.5"><span className="text-ink-muted">Billing</span><span className="font-medium text-ink">Pay-as-you-go</span></li>
            <li className="flex items-center justify-between gap-3 py-2.5"><span className="text-ink-muted">Commission</span><span className="font-medium text-ink">Paid from your wallet</span></li>
            <li className="flex items-center justify-between gap-3 py-2.5">
              <span className="text-ink-muted">WhatsApp AI orders</span>
              {ai.tone === 'ok' ? (
                <span className="font-medium text-accent-strong flex items-center gap-1.5" data-testid="ai-orders-status" data-tone="ok"><CheckCircle2 className="w-4 h-4 shrink-0" aria-hidden="true" /> {ai.title.replace('New WhatsApp AI orders are ', 'Orders are ')}</span>
              ) : (
                <span className="font-medium text-warning">{ai.title.replace('New WhatsApp AI orders are ', 'Orders are ')}</span>
              )}
            </li>
          </ul>
        </>
      )}
      {trial.stale && <p className="text-xs text-ink-muted">Updating…</p>}
    </Card>
  );
}

/**
 * Things that need the owner's attention, above the dashboard: enforced grace or paused online ordering, and WhatsApp AI orders that
 * are paused or off (with an Add money action only when a top-up really fixes it). Shown only when there is something to say.
 */
export function AccountAlerts({ onAddFunds, canAddFunds, isOwner }: { onAddFunds: () => void; canAddFunds: boolean; isOwner: boolean }) {
  const { data, trial, access, graceLeft } = useBillingSnapshot(false);
  if (!data || data.billing_model !== 'payg' || !trial) return null;
  const ai = aiOrdersView(data);
  if (!access && ai.tone === 'ok') return null;

  return (
    <section className="space-y-3" aria-label="Account alerts" data-testid="billing-status">
      {access && (
        <Card className={`p-4 sm:p-5 border space-y-2 ${TONE[access.tone]}`} role="status" data-testid="commercial-access" data-state={access.state}>
          <p className="text-sm font-semibold flex items-center gap-2">
            {access.state === 'paused' ? <PauseCircle className="w-4 h-4 shrink-0" aria-hidden="true" /> : <AlertTriangle className="w-4 h-4 shrink-0" aria-hidden="true" />}
            {access.title}
          </p>
          <p className="text-sm leading-5">{access.detail}</p>
          {access.state === 'grace' && graceLeft !== null && (
            <p className="text-sm font-semibold" data-testid="grace-countdown" aria-live="off">
              {graceLeft > 0 ? `Time left: ${formatRemaining(graceLeft)}` : 'The deadline has passed — checking the latest status…'}
            </p>
          )}
          <ul className="flex flex-wrap gap-2 pt-1" aria-label="Online ordering channels">
            {access.channels.map((c) => (
              <li key={c.key} className={`text-[11px] font-medium px-2 py-0.5 rounded-full ${c.open ? 'bg-accent-soft text-accent-strong' : 'bg-danger-soft text-danger'}`} data-testid={`channel-${c.key}`}>
                {c.label}: {c.open ? 'open' : 'paused'}
              </li>
            ))}
          </ul>
        </Card>
      )}
      {ai.tone !== 'ok' && (
        <Card className={`p-4 sm:p-5 border space-y-2 ${TONE[ai.tone]}`} data-testid="ai-orders-status" data-tone={ai.tone}>
          <p className="text-sm font-semibold flex items-center gap-2"><Info className="w-4 h-4 shrink-0" aria-hidden="true" /> {ai.title}</p>
          <p className="text-sm leading-5">{ai.detail}</p>
          {ai.topUp && (
            isOwner ? (
              <Button size="sm" onClick={onAddFunds} disabled={!canAddFunds} data-testid="overview-add-funds">Add money</Button>
            ) : (
              <p className="text-sm font-medium" data-testid="overview-owner-only">Only the restaurant owner can add money.</p>
            )
          )}
        </Card>
      )}
    </section>
  );
}

/**
 * Your charges: what the commission is now and after the trial, the per-order limits and which orders are charged, at a glance.
 * Rates always come from the server (never guessed; "unavailable" when unreadable). The technical detail, including this month's
 * totals, is behind "How charges work".
 */
export function ChargesSection({ onAddFunds }: { onAddFunds?: () => void } = {}) {
  const { summary, data } = useBillingSnapshot(false);   // the trial card already watches the server deadlines
  if (summary.isLoading || summary.isError || !data || data.billing_model !== 'payg') return null;

  const commission = data.commission ?? null;
  const trialActive = data.trial.state === 'active';
  const trialEnd = formatInZone(data.trial.ends_at, data.timezone);
  const terms = trialActive ? (commission?.after_trial ?? null) : (commission?.current ?? null);
  const month = commission?.this_month ?? null;
  const limits = terms
    ? [
      terms.minimum_fee_minor !== null && terms.minimum_fee_minor > 0 ? `at least ${formatPkrMinor(terms.minimum_fee_minor)} per order` : null,
      terms.maximum_fee_minor !== null ? `at most ${formatPkrMinor(terms.maximum_fee_minor)} per order (cap)` : null,
    ].filter(Boolean).join(', ') || 'No minimum or cap per order'
    : null;

  return (
    <Card className="p-5 sm:p-6 flex flex-col gap-4" data-testid="commission-card" aria-label="Your charges">
      <h2 className="text-sm font-semibold text-ink-muted flex items-center gap-2">
        <span className="rounded-xl bg-accent-soft text-accent border border-accent/30 p-2" aria-hidden="true"><Percent className="w-4 h-4" /></span>
        Your charges
      </h2>

      <dl className={`grid gap-3 ${trialActive ? 'sm:grid-cols-2' : ''}`} data-testid="commission-terms">
        {trialActive && (
          <div className="rounded-xl border border-line bg-counter/60 p-4">
            <dt className="text-sm font-semibold text-ink">Now · free trial</dt>
            <dd className="text-3xl font-bold text-ink mt-1" data-testid="commission-trial-rate">0%</dd>
            <dd className="text-sm text-ink-muted mt-1" data-testid="commission-trial">No commission on orders placed before {trialEnd}.</dd>
          </div>
        )}
        <div className="rounded-xl border border-line bg-counter p-4">
          <dt className="text-sm font-medium text-ink-muted">{trialActive ? 'After your trial' : 'Your PAYG rate'}</dt>
          {terms ? (
            <>
              <dd className="text-3xl font-bold text-ink mt-1" data-testid="commission-rate">{formatRate(terms.rate_basis_points)}</dd>
              <dd className="text-xs text-ink-muted mt-1" data-testid="commission-limits">{limits}</dd>
            </>
          ) : (
            <dd className="text-sm leading-5 text-warning mt-1" role="status" data-testid={trialActive ? 'commission-paid-unavailable' : 'commission-terms-unavailable'}>
              Your commission rate could not be read right now. Please contact OrderPilot support. No rate is shown rather than a guessed one.
            </dd>
          )}
        </div>
      </dl>

      {terms?.channels_sentence ? (
        <>
          <CommissionChannelsInfo afterTrial={trialActive} terms={terms} channels={commission?.channels} onAddFunds={onAddFunds} />
          <p className="text-sm text-ink" data-testid="commission-who"><span data-testid="commission-basis">The rate applies {commissionBasis(terms)}.</span></p>
        </>
      ) : (
        <p className="text-sm text-ink" data-testid="commission-who">
          Charged on completed WhatsApp AI orders only. Table QR and web orders are free.
          {terms && <span data-testid="commission-basis"> The rate applies {commissionBasis(terms)}.</span>}
        </p>
      )}
      {terms && termsSourceNote(terms.source) && (
        <p className="text-sm text-ink-muted" data-testid="commission-source">{termsSourceNote(terms.source)}</p>
      )}

      {month && (
        <div className="rounded-xl border border-line p-3" data-testid="commission-month-summary">
          <p className="text-sm font-medium text-ink-muted">{monthLabel(month.period_start, month.timezone)} · commission</p>
          <dl className="grid grid-cols-3 gap-2 pt-1.5 text-xs">
            <div><dt className="text-ink-muted">Charged</dt><dd className="text-base font-bold text-ink tabular-nums" data-testid="month-gross-summary">{formatPkrMinor(month.gross_minor)}</dd><dd className="text-ink-muted">{month.charged_orders} order{month.charged_orders === 1 ? '' : 's'}</dd></div>
            <div><dt className="text-ink-muted">Refunded</dt><dd className="text-base font-bold text-ink tabular-nums" data-testid="month-refunded-summary">{formatPkrMinor(month.refunded_minor)}</dd><dd className="text-ink-muted">{month.refunds} refund{month.refunds === 1 ? '' : 's'}</dd></div>
            <div><dt className="text-ink-muted">Net</dt><dd className="text-base font-bold text-ink tabular-nums" data-testid="month-net-summary">{formatPkrMinor(month.net_minor)}</dd></div>
          </dl>
        </div>
      )}

      <details className="rounded-xl border border-line p-3 text-sm text-ink mt-auto" data-testid="how-charges-work">
        <summary className="cursor-pointer font-semibold text-ink text-sm">How charges work</summary>
        <div className="space-y-2 pt-2 leading-5">
          {terms && <p data-testid="commission-sentence">{commissionSentence(terms, formatPkrMinor)}</p>}
          <p>Each order keeps the rate in force when it was placed. The commission is held from your wallet while the order is open, paid when the order is completed, and released if it is cancelled.</p>
          <p>If OrderPilot refunds a commission, the amount is returned to your wallet.</p>
        </div>
      </details>
    </Card>
  );
}

export type { BillingSummary };
