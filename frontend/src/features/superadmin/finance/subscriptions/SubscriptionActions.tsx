import { useEffect, useMemo, useState } from 'react';
import { useQuery } from '@tanstack/react-query';
import { Button } from '../../../../components/ui/button';
import { usePlans } from '../plans/planApi';
import { useRestoreFocus } from '../plans/useRestoreFocus';
import { ControlDialog, fieldCls } from './ControlDialog';
import { subscriptionApi, useSubscriptionMutations } from './subscriptionApi';
import { dayToIso, formatDate, isoToDay, mapSubscriptionError, money, newIdempotencyKey, priceDeltaLabel, type SubscriptionErrorInfo } from './subscriptionLogic';
import { useServicingDisabled } from './servicingStore';
import { Explain, SERVICING_OFF_HINT } from './SubscriptionUi';
import type { AdminSubscription, SubscriptionAdminDetail } from './subscriptionTypes';

type Kind = 'assign' | 'cancel' | 'uncancel' | 'complimentary' | 'schedule' | 'unschedule';

interface Props {
  businessId: string;
  detail: SubscriptionAdminDetail;
  /** Called with the plain-language result of a finished action (rendered in a polite live region by the card). */
  onDone: (message: string) => void;
}

/** A published plan version a restaurant can be put on. Archived plans are not offered; private plans are (SuperAdmin-assignable only). */
function useVersionOptions() {
  const plans = usePlans('published');
  return useMemo(() => (plans.data ?? []).filter((p) => p.current_version).map((p) => ({
    id: p.current_version!.id, label: `${p.internal_name} · ${p.current_version!.name} v${p.current_version!.version} · ${money(p.current_version!.price_minor)} per month`, price: p.current_version!.price_minor,
  })), [plans.data]);
}

/** The audited action buttons and their dialogs. Every dialog needs a reason, is keyboard operable and returns focus to the button that opened it. */
export function SubscriptionActions({ businessId, detail, onDone }: Props) {
  const m = useSubscriptionMutations();
  const servicingOff = useServicingDisabled();
  const focus = useRestoreFocus('[data-testid="business-subscription"]');
  const [kind, setKind] = useState<Kind | null>(null);
  const [error, setError] = useState<SubscriptionErrorInfo | null>(null);
  const [key, setKey] = useState('');
  const sub = detail.subscription;
  const a = detail.actions;
  const switchedOff = servicingOff || !detail.servicing_enabled;
  const blocked = switchedOff || detail.transition_pending;
  const hint = switchedOff ? SERVICING_OFF_HINT : detail.transition_pending ? 'A billing-model switch is pending for this restaurant.' : undefined;

  const open = (k: Kind) => { focus.remember(); setError(null); setKey(newIdempotencyKey()); setKind(k); };
  const close = () => setKind(null);
  const run = async (fn: () => Promise<unknown>, message: string) => {
    setError(null);
    try { await fn(); onDone(message); close(); } catch (e) { setError(mapSubscriptionError(e)); }
  };
  const btn = (k: Kind, label: string, enabled: boolean, testId: string, variant: 'outline' | 'destructive' | 'default' = 'outline') => (
    <Button size="sm" variant={variant} disabled={!enabled || blocked} title={blocked ? hint : undefined} onClick={() => open(k)} data-testid={testId}>{label}</Button>
  );

  return (
    <div className="space-y-2" data-testid="subscription-actions">
      {detail.transition_pending && (
        <p role="status" className="rounded-lg border border-warning/30 bg-warning-soft p-3 text-sm text-warning" data-testid="transition-pending">A billing-model switch is pending for this restaurant, so subscription controls are unavailable until it has run or been cancelled.</p>
      )}
      <div className="flex flex-wrap gap-2" role="group" aria-label="Subscription actions">
        {detail.can_assign && btn('assign', 'Assign subscription…', true, 'action-assign', 'default')}
        {sub && btn('cancel', 'Cancel subscription…', a.cancel_at_period_end || a.cancel_immediately, 'action-cancel')}
        {sub && btn('uncancel', 'Withdraw cancellation…', a.uncancel, 'action-uncancel')}
        {sub && btn('complimentary', 'Grant free months…', a.complimentary, 'action-complimentary')}
        {sub && btn('schedule', 'Schedule plan change…', a.schedule_plan_change, 'action-schedule')}
        {sub && btn('unschedule', 'Cancel scheduled change…', a.cancel_plan_change, 'action-unschedule')}
      </div>

      <AssignDialog open={kind === 'assign'} pending={m.assign.isPending} error={error} onCancel={close} onCloseAutoFocus={focus.onCloseAutoFocus}
        onConfirm={(reason, versionId) => run(() => m.assign.mutateAsync({ businessId, key, plan_version_id: versionId, reason }), 'Subscription assigned. The initial invoice is issued when it is due.')} />
      {sub && (
        <>
          <CancelDialog open={kind === 'cancel'} sub={sub} canPeriodEnd={a.cancel_at_period_end} canImmediate={a.cancel_immediately} pending={m.cancelSubscription.isPending} error={error} onCancel={close} onCloseAutoFocus={focus.onCloseAutoFocus}
            onConfirm={(reason, mode) => run(() => m.cancelSubscription.mutateAsync({ businessId, key, mode, reason, lock_version: sub.lock_version, confirm_immediate: mode === 'immediate' ? true : undefined }),
              mode === 'immediate' ? 'Subscription cancelled now. No money was moved.' : `Cancellation scheduled for ${formatDate(sub.status.covered_until)}. Coverage continues until then. No money was moved.`)} />
          <ControlDialog open={kind === 'uncancel'} title="Withdraw cancellation" description="The subscription keeps renewing as before. Only a cancellation that has not taken effect can be withdrawn."
            confirmLabel="Withdraw cancellation" pending={m.uncancel.isPending} error={error} onCancel={close} onCloseAutoFocus={focus.onCloseAutoFocus} testId="uncancel-dialog"
            onConfirm={(reason) => run(() => m.uncancel.mutateAsync({ businessId, key, reason, lock_version: sub.lock_version }), 'Cancellation withdrawn. The subscription continues.')}>
            <Explain tone="neutral">
              The cancellation is due on {formatDate(sub.cancellation.effective_at)}. Once that moment has passed the subscription is closed and cannot be reopened. A plan change that the cancellation removed is not restored: schedule it again if it is still wanted.
            </Explain>
          </ControlDialog>
          <ComplimentaryDialog open={kind === 'complimentary'} sub={sub} pending={m.complimentary.isPending} error={error} onCancel={close} onCloseAutoFocus={focus.onCloseAutoFocus}
            onConfirm={(reason, months) => run(() => m.complimentary.mutateAsync({ businessId, key, months, reason, lock_version: sub.lock_version }), `${months} free month${months === 1 ? '' : 's'} granted.`)} />
          <ScheduleDialog open={kind === 'schedule'} businessId={businessId} sub={sub} pending={m.schedulePlanChange.isPending} error={error} onCancel={close} onCloseAutoFocus={focus.onCloseAutoFocus}
            onConfirm={(p) => run(() => m.schedulePlanChange.mutateAsync({ businessId, key, lock_version: sub.lock_version, ...p }), 'Plan change scheduled. The restaurant is notified through its subscription notices.')} />
          <ControlDialog open={kind === 'unschedule'} title="Cancel scheduled plan change"
            description={sub.scheduled_change?.plan_version ? `${sub.scheduled_change.plan_version.name} v${sub.scheduled_change.plan_version.version} from ${formatDate(sub.scheduled_change.effective_period_start)} will not happen.` : 'The scheduled change will not happen.'}
            confirmLabel="Cancel scheduled change" destructive pending={m.cancelPlanChange.isPending} error={error} onCancel={close} onCloseAutoFocus={focus.onCloseAutoFocus} testId="unschedule-dialog"
            onConfirm={(reason) => run(() => m.cancelPlanChange.mutateAsync({ businessId, key, reason, lock_version: sub.lock_version }), 'Scheduled plan change cancelled. The plan stays as it is.')}>
            <Explain>The restaurant keeps its current plan and price. It can only be cancelled while no invoice for the new plan has been issued.</Explain>
          </ControlDialog>
        </>
      )}
    </div>
  );
}

function AssignDialog({ open, pending, error, onCancel, onConfirm, onCloseAutoFocus }: { open: boolean; pending: boolean; error: SubscriptionErrorInfo | null; onCancel: () => void; onCloseAutoFocus: (e: Event) => void; onConfirm: (reason: string, versionId: string) => void }) {
  const options = useVersionOptions();
  const [versionId, setVersionId] = useState('');
  useEffect(() => { if (open) setVersionId(''); }, [open]);
  return (
    <ControlDialog open={open} title="Assign subscription" description="Start this restaurant's monthly subscription on a plan. This never changes its billing model." confirmLabel="Assign subscription"
      valid={!!versionId} pending={pending} error={error} onCancel={onCancel} onCloseAutoFocus={onCloseAutoFocus} onConfirm={(reason) => onConfirm(reason, versionId)} testId="assign-dialog">
      <label className="block text-sm font-medium text-ink">Plan version
        <select className={fieldCls} value={versionId} onChange={(e) => setVersionId(e.target.value)} data-testid="assign-version" required aria-required="true">
          <option value="">{options.length === 0 ? 'No published plans' : 'Choose a plan version'}</option>
          {options.map((o) => <option key={o.id} value={o.id}>{o.label}</option>)}
        </select>
      </label>
      <Explain tone="neutral">The restaurant&apos;s own free trial is kept and is never repeated. The first invoice is issued when it is due, and the restaurant pays it like any other invoice.</Explain>
    </ControlDialog>
  );
}

function CancelDialog({ open, sub, canPeriodEnd, canImmediate, pending, error, onCancel, onConfirm, onCloseAutoFocus }: { open: boolean; sub: AdminSubscription; canPeriodEnd: boolean; canImmediate: boolean; pending: boolean; error: SubscriptionErrorInfo | null; onCancel: () => void; onCloseAutoFocus: (e: Event) => void; onConfirm: (reason: string, mode: 'period_end' | 'immediate') => void }) {
  const [mode, setMode] = useState<'period_end' | 'immediate'>('period_end');
  useEffect(() => { if (open) setMode(canPeriodEnd ? 'period_end' : 'immediate'); }, [open, canPeriodEnd]);
  const covered = sub.status.covered_until;
  return (
    <ControlDialog open={open} title="Cancel subscription" description="Choose when the subscription ends. No money is moved by either option." confirmLabel={mode === 'immediate' ? 'Cancel now' : 'Cancel at period end'} destructive={mode === 'immediate'}
      confirmation={mode === 'immediate' ? 'I understand coverage and access end now and the subscription cannot be reopened.' : undefined}
      pending={pending} error={error} onCancel={onCancel} onCloseAutoFocus={onCloseAutoFocus} onConfirm={(reason) => onConfirm(reason, mode)} testId="cancel-dialog">
      <fieldset className="space-y-2 text-sm text-ink">
        <legend className="mb-1 font-medium">When should it end?</legend>
        <label className="flex items-start gap-2"><input type="radio" name="cancel-mode" className="mt-1" checked={mode === 'period_end'} onChange={() => setMode('period_end')} data-testid="cancel-mode-period-end" disabled={!canPeriodEnd} />
          <span><strong>At the end of the paid period</strong> (recommended){covered ? `: coverage continues until ${formatDate(covered)}` : ''}. No further invoices are issued. It can be withdrawn until then.</span></label>
        <label className="flex items-start gap-2"><input type="radio" name="cancel-mode" className="mt-1" checked={mode === 'immediate'} onChange={() => setMode('immediate')} data-testid="cancel-mode-immediate" disabled={!canImmediate} />
          <span><strong>Immediately</strong> (exceptional): coverage ends now, whatever was paid. Refunds are a separate step.</span></label>
      </fieldset>
      {mode === 'immediate' && <Explain>This ends the restaurant&apos;s plan access now. It cannot be undone and nothing is refunded automatically.</Explain>}
    </ControlDialog>
  );
}

function ComplimentaryDialog({ open, sub, pending, error, onCancel, onConfirm, onCloseAutoFocus }: { open: boolean; sub: AdminSubscription; pending: boolean; error: SubscriptionErrorInfo | null; onCancel: () => void; onCloseAutoFocus: (e: Event) => void; onConfirm: (reason: string, months: number) => void }) {
  const [months, setMonths] = useState(1);
  useEffect(() => { if (open) setMonths(1); }, [open]);
  return (
    <ControlDialog open={open} title="Grant free months" description="Adds complimentary coverage after what is already covered. No invoice or payment is created." confirmLabel="Grant free months"
      confirmation={`I confirm ${months} free month${months === 1 ? '' : 's'} are granted to this restaurant.`}
      pending={pending} error={error} onCancel={onCancel} onCloseAutoFocus={onCloseAutoFocus} onConfirm={(reason) => onConfirm(reason, months)} testId="complimentary-dialog">
      <label className="block text-sm font-medium text-ink">Months
        <select className={fieldCls} value={months} onChange={(e) => setMonths(Number(e.target.value))} data-testid="complimentary-months">
          {Array.from({ length: 12 }, (_, i) => i + 1).map((n) => <option key={n} value={n}>{n}</option>)}
        </select>
      </label>
      <p className="text-xs text-ink-muted" data-testid="complimentary-hint">Coverage currently runs until {formatDate(sub.status.covered_until)}. The free period starts there (or now, if coverage has ended).</p>
    </ControlDialog>
  );
}

interface SchedulePayload { plan_version_id: string; effective_start: string; reason: string; confirm_price_delta_minor: number; consent_reference?: string }

function ScheduleDialog({ open, businessId, sub, pending, error, onCancel, onConfirm, onCloseAutoFocus }: { open: boolean; businessId: string; sub: AdminSubscription; pending: boolean; error: SubscriptionErrorInfo | null; onCancel: () => void; onCloseAutoFocus: (e: Event) => void; onConfirm: (p: SchedulePayload) => void }) {
  const options = useVersionOptions().filter((o) => o.id !== sub.plan_version?.id);
  const [versionId, setVersionId] = useState('');
  const [consented, setConsented] = useState(false);
  const [consentRef, setConsentRef] = useState('');
  const [day, setDay] = useState('');
  useEffect(() => { if (open) { setVersionId(''); setConsented(false); setConsentRef(''); setDay(''); } }, [open]);
  const preview = useQuery({
    queryKey: ['sub-plan-change-preview', businessId, versionId, consented],
    queryFn: () => subscriptionApi.planChangePreview(businessId, versionId, consented),
    enabled: open && !!versionId, retry: false,
  });
  const p = preview.data;
  useEffect(() => { if (p && !day && p.suggested_effective_start) setDay(isoToDay(p.suggested_effective_start)); }, [p, day]);
  const effectiveIso = !p || !day ? '' : p.suggested_effective_start && day === isoToDay(p.suggested_effective_start) ? p.suggested_effective_start : dayToIso(day);
  const earliestDay = p ? isoToDay(p.earliest_effective_start) : '';
  const tooSoon = !!p && !!day && day < earliestDay;
  const consentOk = !consented || consentRef.trim().length >= 3;
  const valid = !!p && !!effectiveIso && !tooSoon && consentOk;
  return (
    <ControlDialog open={open} title="Schedule plan change" description="The plan changes at a renewal, never immediately. There is no proration, overlap or credit." confirmLabel="Schedule change" valid={valid}
      confirmation={p ? `I confirm the monthly price changes by ${priceDeltaLabel(p.price_delta_minor)} from ${formatDate(effectiveIso)}.` : undefined}
      pending={pending} error={error} onCancel={onCancel} onCloseAutoFocus={onCloseAutoFocus} testId="schedule-dialog"
      onConfirm={(reason) => p && onConfirm({ plan_version_id: versionId, effective_start: effectiveIso, reason, confirm_price_delta_minor: p.price_delta_minor, consent_reference: consented ? consentRef.trim() : undefined })}>
      <label className="block text-sm font-medium text-ink">New plan version
        <select className={fieldCls} value={versionId} onChange={(e) => { setVersionId(e.target.value); setDay(''); }} data-testid="schedule-version" required aria-required="true">
          <option value="">{options.length === 0 ? 'No other published plan version' : 'Choose a plan version'}</option>
          {options.map((o) => <option key={o.id} value={o.id}>{o.label}</option>)}
        </select>
      </label>
      {preview.isError && <p role="alert" className="text-sm text-danger" data-testid="preview-error">{mapSubscriptionError(preview.error).message}</p>}
      {p && (
        <div className="rounded-lg border border-line bg-counter p-3 text-sm text-ink" data-testid="plan-change-preview" aria-live="polite">
          <p><strong>{p.from.name} v{p.from.version}</strong> {money(p.from.price_minor)} to <strong>{p.to.name} v{p.to.version}</strong> {money(p.to.price_minor)} per month</p>
          <p className="mt-1" data-testid="price-delta">{p.direction === 'upgrade' ? 'Upgrade' : p.direction === 'downgrade' ? 'Downgrade' : 'Same price'}: {priceDeltaLabel(p.price_delta_minor)}.</p>
          <p className="mt-1 text-xs text-ink-muted">At least {p.notice_days} days&apos; notice, so the earliest start is {formatDate(p.earliest_effective_start)}.</p>
        </div>
      )}
      <label className="block text-sm font-medium text-ink">Takes effect from
        <input type="date" className={fieldCls} value={day} min={earliestDay || undefined} onChange={(e) => setDay(e.target.value)} disabled={!p} data-testid="schedule-day" required aria-required="true" aria-invalid={tooSoon} />
      </label>
      {tooSoon && <p role="alert" className="text-sm text-danger" data-testid="too-soon">That date is before the notice period ends. Pick a later date, or record the customer&apos;s consent.</p>}
      <label className="flex items-start gap-2 text-sm text-ink">
        <input type="checkbox" className="mt-1" checked={consented} onChange={(e) => { setConsented(e.target.checked); setDay(''); }} data-testid="schedule-consent" />
        <span>The customer asked for or agreed to this change in writing (a shorter notice is then allowed).</span>
      </label>
      {consented && (
        <label className="block text-sm font-medium text-ink">Consent reference (ticket or message id)
          <input className={fieldCls} value={consentRef} maxLength={160} onChange={(e) => setConsentRef(e.target.value)} data-testid="schedule-consent-ref" required aria-required="true" />
        </label>
      )}
    </ControlDialog>
  );
}
