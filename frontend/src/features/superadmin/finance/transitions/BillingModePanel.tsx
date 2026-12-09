import { useState } from 'react';
import { AlertTriangle, CheckCircle2 } from 'lucide-react';
import { Badge } from '../../../../components/ui/badge';
import { Button } from '../../../../components/ui/button';
import { Skeleton } from '../../../../components/ui/skeleton';
import { PlanReasonDialog } from '../plans/PlanReasonDialog';
import { useRestoreFocus } from '../plans/useRestoreFocus';
import { formatDate, formatDateTime } from '../subscriptions/subscriptionLogic';
import { LiveStatus } from '../subscriptions/SubscriptionUi';
import { SwitchDialog, type SwitchSubmit } from './SwitchDialog';
import { useBillingHistory, useReadiness, useTransitionMutations } from './transitionApi';
import { blockerTitle, mapModelError, MODEL_LABEL, newIdempotencyKey, STATUS_LABEL, STATUS_VARIANT, targetFor, type ModelErrorInfo } from './transitionLogic';
import type { Blocker, TargetModel, TransitionRow } from './transitionTypes';

type Dlg =
  | { kind: 'switch'; to: TargetModel }
  | { kind: 'schedule' }
  | { kind: 'fallback'; transition: TransitionRow }
  | { kind: 'cancel' | 'retry' | 'reschedule'; transition: TransitionRow }
  | null;

/** Lists blockers with the plain title, the server's sentence and, for a running add-on, the feature and its end date. */
export function BlockerList({ blockers, tone = 'danger', testId = 'blocker-list' }: { blockers: Blocker[]; tone?: 'danger' | 'neutral'; testId?: string }) {
  if (blockers.length === 0) return null;
  return (
    <ul className={`divide-y rounded-xl border text-sm ${tone === 'danger' ? 'divide-danger/20 border-danger/30 bg-danger-soft/50' : 'divide-line border-line bg-counter/50'}`} data-testid={testId}>
      {blockers.map((b) => (
        <li key={b.code} className="p-3" data-testid="blocker" data-code={b.code}>
          <p className="font-semibold text-ink">{blockerTitle(b)}{b.count ? <span className="ml-1 font-normal text-ink-muted">({b.count})</span> : null}</p>
          <p className="text-ink-muted">{b.message}</p>
          {b.code === 'ACTIVE_PURCHASED_ADDON' && b.details?.addons && (
            <ul className="mt-1 list-disc pl-5 text-ink" data-testid="addon-blocker">
              {b.details.addons.map((a) => <li key={a.sku}>{a.features.join(', ') || a.sku}: runs until {formatDate(a.period_ends_at)}</li>)}
            </ul>
          )}
          {b.note && <p className="mt-1 text-xs text-ink-muted">{b.note}</p>}
        </li>
      ))}
    </ul>
  );
}

/** Billing model of one restaurant inside Business 360: current model and history, readiness preview, switch and schedule, and the pending transition with its recovery actions. */
export function BillingModePanel({ businessId }: { businessId: string }) {
  const history = useBillingHistory(businessId);
  const data = history.data;
  const current = data?.current_model ?? null;
  const target = targetFor(current);
  const pending = data?.pending ?? null;
  const nowReadiness = useReadiness(businessId, target);
  const scheduleReadiness = useReadiness(businessId, current === 'monthly_subscription' && data?.paid_boundary ? 'payg' : null, { when: data?.paid_boundary });
  const m = useTransitionMutations(businessId);
  const focus = useRestoreFocus('[data-testid="billing-model-panel"]');
  const [dialog, setDialog] = useState<Dlg>(null);
  const [error, setError] = useState<ModelErrorInfo | null>(null);
  const [done, setDone] = useState<string | null>(null);
  const [off, setOff] = useState(false);

  const disabled = off || (data ? !data.transitions_enabled : false);
  const offHint = 'Billing-model switching is switched off on this server, so changes are disabled.';
  const open = (d: Exclude<Dlg, null>) => { focus.remember(); setError(null); setDone(null); setDialog(d); };
  const fail = (e: unknown) => { const info = mapModelError(e); if (info.disabled) setOff(true); setError(info); };
  const finish = (text: string) => { setDone(text); setDialog(null); };

  const submitSwitch = async (v: SwitchSubmit, to: TargetModel, cancelPendingId?: string) => {
    setError(null);
    try {
      await m.switchNow.mutateAsync({ to, reason: v.reason, idempotency_key: v.idempotencyKey, plan_version_id: v.planVersionId, pricing_choice: v.pricingChoice, cancel_pending_transition_id: cancelPendingId });
      finish(`Billing model changed to ${MODEL_LABEL[to]}.`);
    } catch (e) { fail(e); }
  };
  const submitSchedule = async (v: SwitchSubmit) => {
    setError(null);
    try {
      await m.schedule.mutateAsync({ reason: v.reason, idempotency_key: v.idempotencyKey, pricing_choice: v.pricingChoice ?? 'payg_terms' });
      finish(`Switch to pay as you go scheduled for ${formatDate(data?.paid_boundary)}.`);
    } catch (e) { fail(e); }
  };

  const busy = m.switchNow.isPending || m.schedule.isPending;

  return (
    <section className="space-y-4 rounded-2xl border border-line/80 bg-paper p-5" aria-labelledby="billing-model-h" data-testid="billing-model-panel">
      <div className="flex flex-wrap items-start justify-between gap-2 border-b border-line/60 pb-3">
        <div>
          <h2 id="billing-model-h" className="text-base font-bold text-ink">Billing model</h2>
          <p className="text-xs text-ink-muted">How this restaurant pays OrderPilot. Every change is checked, audited and never touches wallet balances or past orders.</p>
        </div>
        {data && <Badge variant={current === 'monthly_subscription' ? 'success' : 'neutral'} data-testid="current-model">{current ? MODEL_LABEL[current] : 'Unresolved'}</Badge>}
      </div>

      {disabled && (
        <div role="status" aria-live="polite" className="flex items-start gap-3 rounded-xl border border-warning/30 bg-warning-soft p-3 text-sm text-warning" data-testid="transitions-disabled-banner">
          <AlertTriangle className="mt-0.5 h-4 w-4 shrink-0" aria-hidden="true" />
          <p><span className="font-semibold">Switching is switched off.</span> You can read the history and readiness, and cancel a pending change; switching, scheduling, rescheduling and retrying are disabled.</p>
        </div>
      )}
      <LiveStatus message={done} testId="billing-model-live" />

      {history.isLoading ? <Skeleton className="h-24 w-full" />
        : history.isError ? <p role="alert" className="text-sm text-danger" data-testid="billing-model-error">{mapModelError(history.error).message}</p>
          : data && (
            <>
              {pending && <PendingCard row={pending} disabled={disabled} offHint={offHint} onAction={(kind) => open(kind === 'fallback' ? { kind: 'fallback', transition: pending } : { kind, transition: pending })} />}

              {current === 'legacy_weekly' || current === null ? (
                <p className="text-sm text-ink-muted" data-testid="unsupported-source">This restaurant is on {current ? MODEL_LABEL[current].toLowerCase() : 'an unresolved model'}. Moving it between pay as you go and monthly is not supported from here.</p>
              ) : target && (
                <div className="space-y-3">
                  <h3 className="text-sm font-semibold text-ink">Readiness to move to {MODEL_LABEL[target].toLowerCase()}</h3>
                  {nowReadiness.isLoading ? <Skeleton className="h-12 w-full" /> : nowReadiness.isError ? <p role="alert" className="text-sm text-danger">{mapModelError(nowReadiness.error).message}</p> : nowReadiness.data && (
                    <div data-testid="readiness-now" data-eligible={nowReadiness.data.eligible ? 'yes' : 'no'}>
                      {nowReadiness.data.eligible
                        ? <p className="flex items-center gap-2 text-sm text-success"><CheckCircle2 className="h-4 w-4" aria-hidden="true" />Ready: nothing blocks a switch right now.</p>
                        : <p className="mb-2 text-sm font-semibold text-danger">{nowReadiness.data.blockers.length} blocker{nowReadiness.data.blockers.length === 1 ? '' : 's'} must be cleared first</p>}
                      <BlockerList blockers={nowReadiness.data.blockers} />
                      <BlockerList blockers={nowReadiness.data.advisories} tone="neutral" testId="advisory-list" />
                    </div>
                  )}
                  {current === 'monthly_subscription' && (
                    <div data-testid="readiness-scheduled">
                      <p className="text-sm text-ink-muted">At the end of the paid period ({formatDate(data.paid_boundary)}):</p>
                      {scheduleReadiness.isLoading ? <Skeleton className="mt-1 h-8 w-full" /> : scheduleReadiness.data && (scheduleReadiness.data.eligible
                        ? <p className="mt-1 text-sm text-success">Ready to schedule.</p>
                        : <div className="mt-1"><BlockerList blockers={scheduleReadiness.data.blockers} testId="schedule-blocker-list" /></div>)}
                    </div>
                  )}
                  <div className="flex flex-wrap gap-2">
                    <Button size="sm" disabled={disabled || !!pending || !nowReadiness.data?.eligible || busy} title={disabled ? offHint : pending ? 'A change is already pending.' : !nowReadiness.data?.eligible ? 'Clear the blockers first.' : undefined}
                      onClick={() => open({ kind: 'switch', to: target })} data-testid="open-switch">Switch to {MODEL_LABEL[target].toLowerCase()} now…</Button>
                    {current === 'monthly_subscription' && (
                      <Button size="sm" variant="outline" disabled={disabled || !!pending || !scheduleReadiness.data?.eligible || busy} title={disabled ? offHint : pending ? 'A change is already pending.' : !scheduleReadiness.data?.eligible ? 'Clear the blockers first.' : undefined}
                        onClick={() => open({ kind: 'schedule' })} data-testid="open-schedule">Schedule at end of paid period…</Button>
                    )}
                  </div>
                </div>
              )}

              <div>
                <h3 className="text-sm font-semibold text-ink">History</h3>
                {data.history.length === 0
                  ? <p className="mt-1 text-sm text-ink-muted" data-testid="history-empty">No change recorded. This restaurant resolves from its original billing setup.</p>
                  : (
                    <ol className="mt-2 divide-y divide-line rounded-xl border border-line text-sm" data-testid="model-history">
                      {data.history.slice(0, 8).map((h) => (
                        <li key={h.id} className="p-3" data-testid="history-row">
                          <p className="font-semibold text-ink">{MODEL_LABEL[h.model]}{h.previous_model ? <span className="font-normal text-ink-muted"> (from {MODEL_LABEL[h.previous_model].toLowerCase()})</span> : null}</p>
                          <p className="text-xs text-ink-muted">{formatDateTime(h.effective_from)} · {h.source.replace(/_/g, ' ')}{h.reason ? ` · ${h.reason}` : ''}</p>
                        </li>
                      ))}
                    </ol>
                  )}
              </div>
            </>
          )}

      <SwitchDialog
        open={dialog?.kind === 'switch' || dialog?.kind === 'schedule' || dialog?.kind === 'fallback'}
        mode={dialog?.kind === 'schedule' ? 'schedule' : 'switch'} to={dialog?.kind === 'switch' ? dialog.to : dialog?.kind === 'fallback' ? 'payg' : 'payg'}
        boundary={data?.paid_boundary ?? null} planVersions={data?.plan_versions ?? []} pending={busy} error={error} blockedReason={disabled ? offHint : null} cancelsTransition={dialog?.kind === 'fallback'}
        onCancel={() => setDialog(null)} onCloseAutoFocus={focus.onCloseAutoFocus}
        onSubmit={(v) => {
          if (dialog?.kind === 'schedule') void submitSchedule(v);
          else if (dialog?.kind === 'fallback') void submitSwitch(v, 'payg', dialog.transition.id);
          else if (dialog?.kind === 'switch') void submitSwitch(v, dialog.to);
        }}
      />

      <PlanReasonDialog open={dialog?.kind === 'cancel'} title="Cancel the pending change" description="The restaurant stays on its current billing model and renewal invoicing resumes. The change is kept in the history." confirmLabel="Cancel the change"
        minLength={5} maxLength={500} error={dialog?.kind === 'cancel' && error ? { message: error.message, items: [] } : null} pending={m.cancel.isPending} onCancel={() => setDialog(null)} onCloseAutoFocus={focus.onCloseAutoFocus} testId="cancel-transition-dialog"
        onConfirm={async (reason) => {
          if (dialog?.kind !== 'cancel') return;
          setError(null);
          try { await m.cancel.mutateAsync({ id: dialog.transition.id, reason, lock_version: dialog.transition.lock_version }); finish('The pending change was cancelled.'); } catch (e) { fail(e); }
        }} />
      <PlanReasonDialog open={dialog?.kind === 'retry'} title="Retry the blocked change" description="Runs it now if every blocker is cleared. If something still blocks it, nothing changes and the remaining blockers are listed." confirmLabel="Retry now"
        requireReason={false} blockedReason={disabled ? offHint : null} error={dialog?.kind === 'retry' && error ? { message: error.message, items: error.blockers.map(blockerTitle) } : null} pending={m.retry.isPending} onCancel={() => setDialog(null)} onCloseAutoFocus={focus.onCloseAutoFocus} testId="retry-transition-dialog"
        onConfirm={async () => {
          if (dialog?.kind !== 'retry') return;
          setError(null);
          try { await m.retry.mutateAsync({ id: dialog.transition.id, lock_version: dialog.transition.lock_version }); finish('The change was carried out.'); } catch (e) { fail(e); }
        }} />
      <PlanReasonDialog open={dialog?.kind === 'reschedule'} title="Reschedule the change" description="Moves it to the current end of the paid period. Only possible while that date is still in the future." confirmLabel="Reschedule"
        minLength={5} maxLength={500} blockedReason={disabled ? offHint : null} error={dialog?.kind === 'reschedule' && error ? { message: error.message, items: error.blockers.map(blockerTitle) } : null} pending={m.reschedule.isPending} onCancel={() => setDialog(null)} onCloseAutoFocus={focus.onCloseAutoFocus} testId="reschedule-transition-dialog"
        onConfirm={async (reason) => {
          if (dialog?.kind !== 'reschedule') return;
          setError(null);
          try { await m.reschedule.mutateAsync({ id: dialog.transition.id, reason, idempotency_key: newIdempotencyKey(), lock_version: dialog.transition.lock_version }); finish('The change was rescheduled.'); } catch (e) { fail(e); }
        }} />
    </section>
  );
}

/** The pending (scheduled, blocked or failed) transition with its reasons and the recovery actions the server says are available. */
function PendingCard({ row, disabled, offHint, onAction }: { row: TransitionRow; disabled: boolean; offHint: string; onAction: (kind: 'cancel' | 'retry' | 'reschedule' | 'fallback') => void }) {
  const stuck = row.status === 'blocked' || row.status === 'failed';
  const actions = new Map((row.recovery?.actions ?? []).map((a) => [a.action, a]));
  const can = (name: 'retry' | 'reschedule' | 'cancel' | 'switch_now') => actions.get(name)?.available ?? (name === 'cancel');
  return (
    <div className={`space-y-3 rounded-xl border p-4 ${stuck ? 'border-danger/30 bg-danger-soft/40' : 'border-warning/30 bg-warning-soft/40'}`} data-testid="pending-transition" data-status={row.status}>
      <div className="flex flex-wrap items-center justify-between gap-2">
        <h3 className="text-sm font-semibold text-ink">{stuck ? 'A scheduled change needs your attention' : 'A change is scheduled'}</h3>
        <Badge variant={STATUS_VARIANT[row.status]} data-testid="transition-status">{STATUS_LABEL[row.status]}</Badge>
      </div>
      <p className="text-sm text-ink">{MODEL_LABEL[row.from_model]} to {MODEL_LABEL[row.to_model]}{row.effective_at ? <> at the end of the paid period, <span data-testid="transition-effective">{formatDateTime(row.effective_at)}</span></> : ''}.</p>
      <p className="text-xs text-ink-muted">Reason: {row.reason}</p>
      {!stuck && <p className="text-sm text-ink-muted" data-testid="renewal-skip-note">No renewal invoice is issued for that date. Cancellation changes, plan assignments and extra periods are refused while this is pending.</p>}
      {stuck && (
        <div className="space-y-2" data-testid="recovery">
          <p className="text-sm font-semibold text-danger">{row.status === 'failed' ? 'It failed and was rolled back completely.' : `It could not run (attempt ${row.block_attempts}).`} Nothing was switched and it will not retry by itself.</p>
          <BlockerList blockers={(row.blocked_reasons ?? []).map((b) => ({ code: b.code, message: b.message, count: b.count }))} testId="transition-blockers" />
          {row.recovery?.subscription_lapsed && <p role="alert" className="rounded-lg border border-warning/30 bg-warning-soft p-3 text-sm text-warning" data-testid="lapsed-note">{row.recovery.note}</p>}
          {row.recovery_notes && !row.recovery?.subscription_lapsed && <p className="text-sm text-ink-muted">{row.recovery_notes}</p>}
          <ul className="space-y-1 text-sm text-ink-muted" data-testid="recovery-actions">
            {(row.recovery?.actions ?? []).map((a) => <li key={a.action}><span className="font-semibold text-ink">{ACTION_LABEL[a.action]}</span>: {a.description}</li>)}
          </ul>
        </div>
      )}
      <div className="flex flex-wrap gap-2">
        {stuck && <Button size="sm" disabled={disabled || !can('retry')} title={disabled ? offHint : !can('retry') ? 'Not yet: resolve the blockers first.' : undefined} onClick={() => onAction('retry')} data-testid="transition-retry">Retry…</Button>}
        <Button size="sm" variant="outline" disabled={disabled || !can('reschedule')} title={disabled ? offHint : !can('reschedule') ? 'There is no later paid date to move to.' : undefined} onClick={() => onAction('reschedule')} data-testid="transition-reschedule">Reschedule…</Button>
        <Button size="sm" variant="outline" onClick={() => onAction('cancel')} data-testid="transition-cancel">Cancel change…</Button>
        {stuck && row.to_model === 'payg' && <Button size="sm" variant="outline" disabled={disabled} title={disabled ? offHint : undefined} onClick={() => onAction('fallback')} data-testid="transition-switch-now">Cancel and switch now…</Button>}
      </div>
    </div>
  );
}

const ACTION_LABEL = { retry: 'Retry', reschedule: 'Reschedule', cancel: 'Cancel', switch_now: 'Switch now' } as const;
