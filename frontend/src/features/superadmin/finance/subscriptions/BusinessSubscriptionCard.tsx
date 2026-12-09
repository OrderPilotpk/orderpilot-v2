import { useState } from 'react';
import { Badge } from '../../../../components/ui/badge';
import { Button } from '../../../../components/ui/button';
import { Skeleton } from '../../../../components/ui/skeleton';
import { PlanReasonDialog } from '../plans/PlanReasonDialog';
import { useRestoreFocus } from '../plans/useRestoreFocus';
import { FeatureGrantsPanel } from './FeatureGrantsPanel';
import { SubscriptionActions } from './SubscriptionActions';
import { useBusinessInvoices, useSubscriptionDetail, useSubscriptionMutations } from './subscriptionApi';
import { formatDate, mapSubscriptionError, money, priceDeltaLabel, STATE_LABEL, STATE_VARIANT, type SubscriptionErrorInfo } from './subscriptionLogic';
import { useServicingDisabled } from './servicingStore';
import { useServicingStatusSync } from './subscriptionApi';
import { Explain, LiveStatus, ServicingBanner, SERVICING_OFF_HINT } from './SubscriptionUi';
import type { MonthlySubscriptionSummary, SubscriptionInvoice } from './subscriptionTypes';

const INVOICE_VARIANT = { open: 'warning', paid: 'success', void: 'neutral' } as const;

type Dlg = { kind: 'void'; invoice: SubscriptionInvoice } | { kind: 'reactivate' } | null;

/**
 * The monthly subscription of one restaurant inside Business 360: derived state, coverage timeline, plan version, scheduled change, invoices,
 * feature grants and the audited SuperAdmin controls. `subscription` is the summary the business detail carries (null when the restaurant has
 * none); the card asks the controls API about the rest and renders nothing for a restaurant that is not on the monthly model.
 */
export function BusinessSubscriptionCard({ businessId, subscription: summaryProp }: { businessId: string; subscription?: MonthlySubscriptionSummary | null }) {
  const detailQuery = useSubscriptionDetail(businessId);
  const detail = detailQuery.data;
  const sub = detail?.subscription ?? null;
  const subscription: MonthlySubscriptionSummary | null = sub
    ? { ...sub.status, state: sub.state, subscription_id: sub.id, plan_version_id: sub.plan_version?.id ?? '' }
    : summaryProp ?? null;
  const invoices = useBusinessInvoices(businessId);
  const { voidInvoice, reactivation } = useSubscriptionMutations();
  useServicingStatusSync();
  const servicingOff = useServicingDisabled();
  const focus = useRestoreFocus('[data-testid="business-subscription"]');
  const [dialog, setDialog] = useState<Dlg>(null);
  const [error, setError] = useState<SubscriptionErrorInfo | null>(null);
  const [done, setDone] = useState<string | null>(null);

  if (subscription === null && !(detail && (detail.billing_model === 'monthly_subscription'))) return null;   // not a monthly restaurant (or still loading)

  const list = invoices.data?.data ?? [];
  const entitled = list.find((i) => i.plan_version_id === subscription?.plan_version_id) ?? list.find((i) => i.status !== 'void');
  const lapsed = subscription?.state === 'expired' || subscription?.state === 'grace';
  const hasOpen = list.some((i) => i.status === 'open');
  const start = (d: Exclude<Dlg, null>) => { focus.remember(); setError(null); setDone(null); setDialog(d); };

  return (
    <section className="space-y-4 rounded-2xl border border-line/80 bg-paper p-5" aria-labelledby="monthly-h" data-testid="business-subscription" tabIndex={-1}>
      <div className="flex flex-wrap items-start justify-between gap-2 border-b border-line/60 pb-3">
        <div>
          <h2 id="monthly-h" className="text-base font-bold text-ink">Monthly subscription</h2>
          <p className="text-xs text-ink-muted">State is derived from payments and dates, never stored by hand.</p>
        </div>
        {subscription ? <Badge variant={STATE_VARIANT[subscription.state] ?? 'neutral'} data-testid="sub-state">{STATE_LABEL[subscription.state] ?? subscription.state}</Badge> : <Badge variant="neutral" data-testid="sub-state">No subscription</Badge>}
      </div>
      <ServicingBanner />
      <LiveStatus message={done} testId="subscription-live" />
      {detailQuery.isError && <p role="alert" className="text-sm text-danger" data-testid="detail-error">{mapSubscriptionError(detailQuery.error).message}</p>}
      {subscription === null && <p className="rounded-xl border border-line/60 bg-counter/50 p-3 text-sm text-ink-muted" data-testid="no-subscription">This restaurant is on the monthly model but has no subscription yet. Assign one to start its plan.</p>}
      {subscription && <dl className="grid grid-cols-2 gap-3 text-sm sm:grid-cols-4">
        <div className="rounded-xl border border-line/60 bg-counter/50 p-3"><dt className="text-xs text-ink-muted">Covered until</dt><dd className="mt-1 font-bold text-ink" data-testid="sub-covered-until">{formatDate(subscription.covered_until)}</dd></div>
        <div className="rounded-xl border border-line/60 bg-counter/50 p-3"><dt className="text-xs text-ink-muted">Plan version</dt><dd className="mt-1 font-bold text-ink" data-testid="sub-plan-version">{entitled?.plan_name ? `${entitled.plan_name} v${entitled.plan_version}` : invoices.isLoading ? '…' : subscription.plan_version_id.slice(0, 8)}</dd></div>
        <div className="rounded-xl border border-line/60 bg-counter/50 p-3"><dt className="text-xs text-ink-muted">State since</dt><dd className="mt-1 font-bold text-ink">{formatDate(subscription.since)}</dd></div>
        <div className="rounded-xl border border-line/60 bg-counter/50 p-3"><dt className="text-xs text-ink-muted">{subscription.state === 'grace' ? 'Grace ends' : 'Cancellation'}</dt><dd className="mt-1 font-bold text-ink">{subscription.state === 'grace' ? formatDate(subscription.grace_ends_at) : subscription.cancel_at_period_end ? `At period end (${formatDate(subscription.cancel_effective_at)})` : 'None'}</dd></div>
      </dl>}
      {sub && <SubscriptionDetailBlocks sub={sub} />}
      {detail && <SubscriptionActions businessId={businessId} detail={detail} onDone={(message) => setDone(message)} />}

      <div>
        <div className="flex flex-wrap items-center justify-between gap-2">
          <h3 className="text-sm font-semibold text-ink">Invoices</h3>
          {lapsed && !hasOpen && (
            <Button size="sm" variant="outline" disabled={servicingOff} title={servicingOff ? SERVICING_OFF_HINT : undefined} onClick={() => start({ kind: 'reactivate' })} data-testid="issue-reactivation">Issue reactivation invoice…</Button>
          )}
        </div>
        {invoices.isLoading ? <Skeleton className="mt-2 h-12 w-full" />
          : invoices.isError ? <p role="alert" className="mt-2 text-sm text-danger" data-testid="invoices-error">{mapSubscriptionError(invoices.error).message}</p>
            : list.length === 0 ? <p className="mt-2 text-sm text-ink-muted" data-testid="invoices-empty">No invoices yet.</p> : (
              <ul className="mt-2 divide-y divide-line rounded-xl border border-line text-sm" data-testid="invoice-list">
                {list.map((i) => (
                  <li key={i.id} className="flex flex-wrap items-center justify-between gap-2 p-3" data-testid="invoice-row" data-invoice-id={i.id}>
                    <div className="min-w-0">
                      <p className="font-semibold text-ink">{i.invoice_number} <Badge variant={INVOICE_VARIANT[i.status]}>{i.status === 'void' ? 'Void' : i.status === 'paid' ? 'Paid' : 'Open'}</Badge></p>
                      <p className="text-xs text-ink-muted">{i.kind} · {money(i.amount_minor)} · due {formatDate(i.due_at)}{i.payment ? ` · payment ${i.payment.status.replace('_', ' ')}` : ''}{i.void_reason ? ` · void: ${i.void_reason}` : ''}</p>
                    </div>
                    {i.status === 'open' && (
                      <Button size="sm" variant="outline" disabled={servicingOff} title={servicingOff ? SERVICING_OFF_HINT : undefined} aria-label={`Void invoice ${i.invoice_number}`} onClick={() => start({ kind: 'void', invoice: i })} data-testid="void-invoice">Void…</Button>
                    )}
                  </li>
                ))}
              </ul>
            )}
      </div>

      <FeatureGrantsPanel businessId={businessId} />

      <PlanReasonDialog
        open={dialog?.kind === 'void'} title="Void invoice" description={dialog?.kind === 'void' ? `${dialog.invoice.invoice_number} · ${money(dialog.invoice.amount_minor)}` : ''} confirmLabel="Void invoice" destructive
        minLength={5} maxLength={500} blockedReason={servicingOff ? SERVICING_OFF_HINT : null} error={dialog?.kind === 'void' && error ? { message: error.message, items: [] } : null}
        pending={voidInvoice.isPending} onCancel={() => setDialog(null)} onCloseAutoFocus={focus.onCloseAutoFocus} testId="void-dialog"
        onConfirm={async (reason) => {
          if (dialog?.kind !== 'void') return;
          setError(null);
          try { await voidInvoice.mutateAsync({ id: dialog.invoice.id, reason }); setDone(`Invoice ${dialog.invoice.invoice_number} voided.`); setDialog(null); } catch (e) { setError(mapSubscriptionError(e)); }
        }}
      >
        <Explain>Only an open invoice with no pending or verified payment can be voided. A voided invoice is final. Reject a pending payment first.</Explain>
      </PlanReasonDialog>
      <PlanReasonDialog
        open={dialog?.kind === 'reactivate'} title="Issue reactivation invoice" description="Issues a new invoice at the plan's current price so the restaurant can pay and be covered again." confirmLabel="Issue invoice"
        minLength={5} maxLength={500} blockedReason={servicingOff ? SERVICING_OFF_HINT : null} error={dialog?.kind === 'reactivate' && error ? { message: error.message, items: [] } : null}
        pending={reactivation.isPending} onCancel={() => setDialog(null)} onCloseAutoFocus={focus.onCloseAutoFocus} testId="reactivation-dialog"
        onConfirm={async (reason) => {
          setError(null);
          try { const inv = await reactivation.mutateAsync({ businessId, reason }); setDone(`Reactivation invoice ${inv.invoice_number} issued.`); setDialog(null); } catch (e) { setError(mapSubscriptionError(e)); }
        }}
      />
    </section>
  );
}

/** Scheduled change, cancellation notice and the coverage timeline (periods incl. voided and complimentary). Read only. */
function SubscriptionDetailBlocks({ sub }: { sub: import('./subscriptionTypes').AdminSubscription }) {
  const change = sub.scheduled_change;
  return (
    <div className="space-y-3">
      {change && (
        <div className="rounded-xl border border-line/60 bg-counter/50 p-3 text-sm" data-testid="scheduled-change">
          <p className="font-semibold text-ink">Plan change scheduled</p>
          <p className="text-ink-muted">{sub.plan_version ? `${sub.plan_version.name} v${sub.plan_version.version}` : 'Current plan'} to {change.plan_version ? `${change.plan_version.name} v${change.plan_version.version}` : 'new plan'} from {formatDate(change.effective_period_start)} ({priceDeltaLabel(change.price_delta_minor)}). Notice recorded {formatDate(change.notice_at)}.</p>
        </div>
      )}
      {sub.cancellation.at_period_end && (
        <div className="rounded-xl border border-warning/30 bg-warning-soft p-3 text-sm text-warning" data-testid="cancellation-pending">
          <p className="font-semibold">Cancels on {formatDate(sub.cancellation.effective_at)}</p>
          {sub.cancellation.reason && <p>Reason: {sub.cancellation.reason}</p>}
        </div>
      )}
      <div>
        <h3 className="text-sm font-semibold text-ink">Coverage timeline</h3>
        {sub.coverage_timeline.length === 0 ? <p className="mt-1 text-sm text-ink-muted" data-testid="timeline-empty">No paid or free periods yet{sub.trial_ends_at ? `. Trial until ${formatDate(sub.trial_ends_at)}.` : '.'}</p> : (
          <ol className="mt-2 divide-y divide-line rounded-xl border border-line text-sm" data-testid="coverage-timeline">
            {sub.coverage_timeline.map((p) => (
              <li key={p.id} className="flex flex-wrap items-center justify-between gap-2 p-3" data-testid="period-row" data-source={p.source} data-voided={p.voided ? 'true' : 'false'}>
                <div className="min-w-0">
                  <p className={`font-semibold text-ink ${p.voided ? 'line-through' : ''}`}>{formatDate(p.starts_at)} to {formatDate(p.ends_at)}</p>
                  <p className="text-xs text-ink-muted">{p.plan_version ? `${p.plan_version.name} v${p.plan_version.version}` : ''}{p.reason ? ` · ${p.reason}` : ''}{p.voided ? ` · voided: ${p.void_reason ?? ''}` : ''}</p>
                </div>
                <Badge variant={p.voided ? 'neutral' : p.source === 'complimentary' ? 'warning' : 'success'}>{p.voided ? 'Voided' : p.source === 'complimentary' ? 'Complimentary' : 'Paid'}</Badge>
              </li>
            ))}
          </ol>
        )}
      </div>
    </div>
  );
}
