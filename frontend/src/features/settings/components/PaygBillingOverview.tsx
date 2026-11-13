import { useEffect, useRef, useState } from 'react';
import { useQuery } from '@tanstack/react-query';
import { AlertTriangle, CalendarClock, CheckCircle2, Info, Loader2, PauseCircle, RefreshCw, ShieldCheck, Sparkles } from 'lucide-react';
import { Button } from '../../../components/ui/button';
import { Card } from '../../../components/ui/card';
import { useWorkspaceStore } from '../../../store/workspace.store';
import { billingSummaryApi } from '../api/billingSummaryApi';
import { formatPkrMinor } from '../api/walletBillingApi';
import {
  accessView, aiOrdersView, clockOffsetMs, entitlementRow, formatInZone, formatRemaining, remainingMs, trialView, type Tone,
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

/** Re-renders every `intervalMs` so countdowns move; never used to decide anything. */
function useNow(intervalMs: number): number {
  const [now, setNow] = useState(() => Date.now());
  useEffect(() => {
    const id = window.setInterval(() => setNow(Date.now()), intervalMs);
    return () => window.clearInterval(id);
  }, [intervalMs]);
  return now;
}

/** `queryKey` of the snapshot, shared with the wallet screen so a top-up or a return to the tab re-reads it. */
export const billingSummaryKey = (workspaceId: string | undefined) => ['billing-summary', workspaceId];

/** Short on purpose: both observers of the screen share one fetch, and explicit triggers (refresh, return to the tab, a top-up, a
 * passed deadline) always re-read it. */
export const BILLING_SUMMARY_STALE_MS = 15_000;

/**
 * Phase 8: the PAYG billing hub above the wallet — trial, new WhatsApp AI orders, online ordering (grace / paused) and features.
 * It only DISPLAYS /billing/summary: Laravel enforces every one of these decisions, and an unreadable snapshot hides this panel
 * without touching the wallet below or granting anything.
 */
export function PaygBillingOverview({ onAddFunds, canAddFunds, isOwner }: { onAddFunds: () => void; canAddFunds: boolean; isOwner: boolean }) {
  const workspaceId = useWorkspaceStore((s) => s.currentWorkspace.id);
  const summary = useQuery({ queryKey: billingSummaryKey(workspaceId), queryFn: billingSummaryApi.get, enabled: Boolean(workspaceId), staleTime: BILLING_SUMMARY_STALE_MS });
  const now = useNow(30_000);
  const refetchedFor = useRef<string | null>(null);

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
  const paused = access?.state === 'paused';
  const rows = data.entitlements.map((e) => entitlementRow(e, data.addon_purchases_enabled, data.timezone, paused));
  const activePeriods = data.addon_periods.filter((p) => p.active);

  return (
    <section className="space-y-3" aria-label="Billing status" data-testid="billing-overview">
      <div className="flex flex-wrap items-center justify-between gap-2">
        <p className="text-xs text-slate-500" data-testid="billing-overview-as-of">
          Status as of {formatInZone(data.server_time, data.timezone)}
        </p>
        <Button variant="outline" size="sm" onClick={() => summary.refetch()} disabled={summary.isFetching} aria-label="Refresh billing status">
          <RefreshCw className={`w-3.5 h-3.5 mr-1.5 ${summary.isFetching ? 'animate-spin' : ''}`} aria-hidden="true" /> Refresh status
        </Button>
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
          {(ai.topUp || access) && data.wallet && (
            <p className="text-xs">Available now: <strong data-testid="overview-available">{formatPkrMinor(data.wallet.available_minor)}</strong></p>
          )}
          {(ai.topUp || access) && (
            isOwner ? (
              <Button size="sm" onClick={onAddFunds} disabled={!canAddFunds} data-testid="overview-add-funds">Add funds</Button>
            ) : (
              <p className="text-xs font-medium" data-testid="overview-owner-only">Only the restaurant owner can add funds.</p>
            )
          )}
        </Card>
      </div>

      <Card className="p-4 rounded-2xl border border-slate-200 bg-white space-y-3" data-testid="entitlements">
        <p className="text-sm font-semibold text-slate-900 flex items-center gap-2"><ShieldCheck className="w-4 h-4 text-[#16A34A]" aria-hidden="true" /> Your features</p>
        <ul className="divide-y divide-slate-100">
          {rows.map((r) => (
            <li key={r.feature} className="py-2 flex flex-wrap items-center justify-between gap-2 text-sm" data-testid="entitlement-row" data-feature={r.feature}>
              <span className="text-slate-800">{r.name}</span>
              <span className={`text-[11px] font-medium px-2 py-0.5 rounded-full ${PILL[r.tone]}`}>{r.label}</span>
            </li>
          ))}
        </ul>
        <div className="rounded-xl border border-slate-100 bg-slate-50 p-3 text-xs text-slate-600 space-y-1" data-testid="addons">
          <p className="font-semibold text-slate-800 flex items-center gap-1.5"><Sparkles className="w-3.5 h-3.5" aria-hidden="true" /> Add-ons</p>
          {activePeriods.length > 0 ? (
            <ul className="space-y-0.5">
              {activePeriods.map((p) => (
                <li key={`${p.sku}-${p.period_starts_at}`} data-testid="addon-period">
                  {p.sku}: paid {formatPkrMinor(p.amount_minor)}, {formatInZone(p.period_starts_at, data.timezone)} – {formatInZone(p.period_ends_at, data.timezone)}
                </li>
              ))}
            </ul>
          ) : (
            <p>{data.addon_purchases_enabled ? 'You have no active add-ons.' : 'You have no add-ons. Add-on purchases are not open yet, so nothing is charged.'}</p>
          )}
        </div>
      </Card>
    </section>
  );
}
