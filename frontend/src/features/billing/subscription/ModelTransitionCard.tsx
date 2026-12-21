import { useRef, useState } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { CheckCircle2, Loader2 } from 'lucide-react';
import { Badge } from '../../../components/ui/badge';
import { Button } from '../../../components/ui/button';
import { Card } from '../../../components/ui/card';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '../../../components/ui/dialog';
import { ApiError } from '../../../api/http';
import { useAccessStatus } from '../../../hooks/useAccessStatus';
import { formatInZone } from '../../../lib/billingDisplay';
import { formatPrice } from '../../superadmin/finance/plans/planLogic';
import { subscriptionBillingApi, type OwnerModelTransitionState, type OwnerPaygTerms, type RecommendedPlan } from './subscriptionBillingApi';

function newKey(): string {
  return typeof crypto !== 'undefined' && typeof crypto.randomUUID === 'function' ? crypto.randomUUID() : `mt_${Date.now()}_${Math.random().toString(36).slice(2, 11)}`;
}

/** The PAYG terms exactly as the owner accepts them (every figure is the server's published terms in force). */
export function paygTermsLines(t: OwnerPaygTerms): string[] {
  const cap = t.max_fee_minor == null ? 'with no per-order maximum' : `up to ${formatPrice(t.max_fee_minor)} per order`;
  return [`${t.commission_percent}% commission on each eligible order (${cap})`, `Prepaid wallet, minimum top-up ${formatPrice(t.minimum_topup_minor)}`];
}

const TERMS_CHANGED = new Set(['PAYG_TERMS_CHANGED', 'PRICING_TERMS_CHANGED', 'SUBSCRIPTION_TERMS_CHANGED', 'PLAN_VERSION_NOT_AVAILABLE']);

/**
 * Change billing model, in both directions, as a thin door onto the same checks the SuperAdmin path uses (readiness, rollout control,
 * locks, audit). The page never decides eligibility and never computes a price or a date: it shows what the server says.
 *  - monthly -> pay-as-you-go: scheduled for the end of the period already paid; the consent shows the PAYG terms in force.
 *  - pay-as-you-go -> monthly: the owner picks a published plan and accepts its exact price; it starts now.
 * Orders, wallet, commissions and billing history are kept either way. Shown only while the server says it is available (or one is
 * already pending). Owner only (the parent decides).
 */
/** The first-invoice sentence of the PAYG -> monthly consent, from the dates Laravel reports (QA-BILL-13: never "nothing is charged"). */
function firstInvoiceText(fi: OwnerModelTransitionState['first_invoice'], price: string, timezone: string): string {
  if (fi?.due_now) {
    const graceEnd = formatInZone(fi.grace_ends_at, timezone);
    return graceEnd
      ? `Your first invoice of ${price} is issued now. Please pay it by ${graceEnd}; if it is not paid by then, new orders and the AI assistant stop until it is.`
      : `Your first invoice of ${price} is issued now and is due straight away.`;
  }
  const due = formatInZone(fi?.due_at ?? null, timezone);
  if (due) return `Your free trial continues. Your first invoice of ${price} is due on ${due}.`;
  return `You will receive an invoice of ${price} for your first month on your billing page, and you pay it there.`;
}

export function ModelTransitionCard({ workspaceId, timezone }: { workspaceId: string | null; timezone: string }) {
  const queryClient = useQueryClient();
  const { refresh: refreshAccess } = useAccessStatus();
  const key = ['model-transition', workspaceId];
  const state = useQuery({ queryKey: key, queryFn: subscriptionBillingApi.getModelTransition, enabled: Boolean(workspaceId) });
  const [open, setOpen] = useState(false);
  const [consent, setConsent] = useState(false);
  const [chosen, setChosen] = useState<RecommendedPlan | null>(null);
  const idemKey = useRef<string | null>(null);
  const invalidate = () => queryClient.invalidateQueries({ queryKey: key });
  const close = () => { idemKey.current = null; setOpen(false); setConsent(false); setChosen(null); };

  const data = state.data;
  const toMonthly = data?.to_model === 'monthly_subscription';
  const request = useMutation({
    mutationFn: () => {
      idemKey.current ??= newKey();
      return toMonthly && chosen
        ? subscriptionBillingApi.requestMonthlyTransition(idemKey.current, chosen, data?.pricing_terms_version ?? '')
        : subscriptionBillingApi.requestModelTransition(idemKey.current, data?.payg_terms_version ?? '');
    },
    onSuccess: async () => {
      close();
      await invalidate();
      if (toMonthly) {
        // The restaurant is now on a monthly plan: refresh what the rest of the app knows about the billing model.
        void queryClient.invalidateQueries({ queryKey: ['subscription-overview', workspaceId] });
        try { await refreshAccess(); } catch { /* the page re-reads on its next load */ }
      }
    },
    onError: (e) => {
      // A refused request is never retried under the same key; a changed price or terms is re-read so the owner confirms again.
      if (e instanceof ApiError && e.status !== 0) idemKey.current = null;
      if (e instanceof ApiError && e.code && TERMS_CHANGED.has(e.code)) void invalidate();
    },
  });
  const withdraw = useMutation({ mutationFn: (id: string) => subscriptionBillingApi.withdrawModelTransition(id), onSuccess: () => void invalidate() });

  if (!data || (!data.enabled && !data.pending)) return null;
  const when = formatInZone(data.pending?.effective_at ?? data.effective_at, timezone);
  const readiness = data.readiness;
  const terms = data.payg_terms ?? null;
  const err = request.error;
  const errorText = !(err instanceof ApiError) ? 'We could not send your request. Please try again.'
    : err.code && TERMS_CHANGED.has(err.code) ? 'The price or terms changed while this window was open. We have refreshed them: please review and confirm again.'
    : err.code === 'COMMERCIAL_MODEL_TRANSITIONS_DISABLED' ? 'Changing your billing model is not available right now. Please contact OrderPilot support.'
    : err.status === 409 ? 'This change cannot be requested right now. Check the items listed above and try again, or contact OrderPilot support.'
    : 'We could not send your request. Please try again.';
  const heading = toMonthly ? 'Move to a monthly plan' : 'Switch to pay-as-you-go';
  const blockers = readiness && readiness.blockers.length > 0 && (
    <div role="status" className="rounded-xl border border-warning/30 bg-warning-soft p-3 text-sm text-ink" data-testid="model-transition-blockers">
      <p className="font-medium">This cannot be requested yet:</p>
      <ul className="mt-1 list-disc space-y-0.5 pl-5">{readiness.blockers.map((b) => <li key={b.code}>{b.message}</li>)}</ul>
      <p className="mt-2 text-ink-muted">These are checked by OrderPilot and cannot be skipped. If you need help, contact OrderPilot support.</p>
    </div>
  );
  const advisories = readiness && readiness.advisories.length > 0 && (
    <ul className="list-disc space-y-0.5 pl-5 text-sm text-ink-muted" data-testid="model-transition-advisories">{readiness.advisories.map((b) => <li key={b.code}>{b.message}</li>)}</ul>
  );

  return (
    <Card className="p-4 sm:p-5 rounded-xl space-y-3" data-testid="model-transition-card" aria-labelledby="model-transition-heading">
      <h2 id="model-transition-heading" className="text-base font-semibold text-ink sm:text-lg">{heading}</h2>
      {data.pending ? (
        <>
          <p className="text-sm text-ink" role="status" data-testid="model-transition-pending">
            {data.pending.status === 'scheduled'
              ? `Your restaurant will move to pay-as-you-go on ${when || 'the end of your paid period'}. Until then your monthly plan works as usual.`
              : 'Your request to switch to pay-as-you-go needs OrderPilot approval before it can go ahead. Your monthly plan keeps working and nothing has changed.'}
          </p>
          {data.pending.withdrawable === false ? (
            <p className="text-sm text-ink-muted" data-testid="model-transition-arranged">This change was arranged by OrderPilot, so only OrderPilot can withdraw it. Please contact support if you want to keep your monthly plan.</p>
          ) : (
            <Button type="button" variant="outline" className="min-h-11" disabled={withdraw.isPending} onClick={() => withdraw.mutate(data.pending!.id)} data-testid="model-transition-withdraw">
              {withdraw.isPending && <Loader2 className="h-4 w-4 animate-spin" aria-hidden="true" />}Keep my monthly plan
            </Button>
          )}
          {withdraw.isError && <p role="alert" className="text-sm text-danger" data-testid="model-transition-withdraw-error">
            {withdraw.error instanceof ApiError && withdraw.error.code === 'COMMERCIAL_MODEL_TRANSITION_NOT_WITHDRAWABLE'
              ? 'This change was arranged by OrderPilot, so only OrderPilot can withdraw it. Please contact support.'
              : 'We could not withdraw the request. Please try again.'}
          </p>}
        </>
      ) : toMonthly ? (
        <>
          <p className="text-sm text-ink-muted">
            Choose a monthly plan instead of pay-as-you-go. It starts as soon as you confirm. Your wallet balance, orders, commissions you already owe and billing history are kept, and a free trial that already ran is never restarted.
          </p>
          {blockers}
          {advisories}
          <ul className="grid gap-3 md:grid-cols-2" data-testid="model-transition-plans">
            {(data.plans ?? []).map((p) => (
              <li key={p.plan_version_id} data-testid={`model-transition-plan-${p.slug}`} className="flex flex-col gap-3 rounded-xl border border-line bg-paper p-4">
                <div className="flex items-center justify-between gap-2">
                  <h3 className="text-base font-semibold text-ink">{p.name}</h3>
                  <Badge variant="neutral">Monthly</Badge>
                </div>
                <p className="text-ink"><span className="text-2xl font-bold tracking-tight tabular-nums">{formatPrice(p.price.amount_minor)}</span> <span className="text-sm text-ink-muted">per month</span></p>
                {p.description && <p className="text-sm text-ink-muted">{p.description}</p>}
                <ul className="space-y-1 text-sm text-ink">
                  {p.features.map((f) => (
                    <li key={f.key} className="flex items-start gap-2"><CheckCircle2 className="mt-0.5 h-4 w-4 shrink-0 text-accent" aria-hidden="true" /><span>{f.label}</span></li>
                  ))}
                </ul>
                <Button type="button" variant="outline" className="mt-auto min-h-11" disabled={!readiness?.eligible} onClick={() => { setConsent(false); request.reset(); setChosen(p); setOpen(true); }} data-testid={`model-transition-choose-${p.slug}`}>
                  Choose {p.name}
                </Button>
              </li>
            ))}
          </ul>
        </>
      ) : (
        <>
          <p className="text-sm text-ink-muted">
            You can ask to move from your monthly plan to pay-as-you-go billing. Nothing changes now: your plan keeps working until{' '}
            <strong className="text-ink">{when || 'the end of your paid period'}</strong>. Your orders, wallet and billing history are kept, and OrderPilot does not move you automatically.
          </p>
          {blockers}
          {advisories}
          <Button type="button" variant="outline" className="min-h-11" disabled={!readiness?.eligible || !terms} onClick={() => { setConsent(false); request.reset(); setOpen(true); }} data-testid="model-transition-open">Request the switch</Button>
        </>
      )}
      <Dialog open={open} onOpenChange={(o) => (o ? setOpen(true) : close())}>
        <DialogContent data-testid="model-transition-dialog">
          {toMonthly && chosen ? (
            <>
              <DialogHeader>
                <DialogTitle>Move to {chosen.name}?</DialogTitle>
                <DialogDescription data-testid="model-transition-first-invoice">Your monthly plan starts now and pay-as-you-go ends. {firstInvoiceText(data.first_invoice, formatPrice(chosen.price.amount_minor), timezone)}</DialogDescription>
              </DialogHeader>
              <div className="rounded-xl border border-line bg-counter p-3 text-sm text-ink" data-testid="model-transition-terms">
                <p className="font-medium">You are accepting</p>
                <p className="mt-1"><strong>{chosen.name}</strong> at <strong>{formatPrice(chosen.price.amount_minor)}</strong> per month, starting now.</p>
                <p className="mt-1 text-ink-muted">Pay-as-you-go commission no longer applies to new orders. Earlier orders and what you already owe are unchanged.</p>
              </div>
              <label className="flex items-start gap-2 text-sm text-ink">
                <input type="checkbox" className="mt-1 h-4 w-4" checked={consent} onChange={(e) => setConsent(e.target.checked)} data-testid="model-transition-consent" />
                <span>I agree to move to {chosen.name} at {formatPrice(chosen.price.amount_minor)} per month, starting now, and to pay the first invoice when it is due.</span>
              </label>
            </>
          ) : (
            <>
              <DialogHeader>
                <DialogTitle>Switch to pay-as-you-go?</DialogTitle>
                <DialogDescription>Your monthly plan ends on {when || 'the end of your paid period'} and your restaurant then moves to pay-as-you-go billing. Payments already made are not refunded. You can withdraw this request any time before then.</DialogDescription>
              </DialogHeader>
              {terms && (
                <div className="rounded-xl border border-line bg-counter p-3 text-sm text-ink" data-testid="model-transition-terms">
                  <p className="font-medium">Pay-as-you-go terms you are accepting</p>
                  <ul className="mt-1 list-disc space-y-0.5 pl-5">{paygTermsLines(terms).map((l) => <li key={l}>{l}</li>)}</ul>
                </div>
              )}
              <label className="flex items-start gap-2 text-sm text-ink">
                <input type="checkbox" className="mt-1 h-4 w-4" checked={consent} onChange={(e) => setConsent(e.target.checked)} data-testid="model-transition-consent" />
                <span>I understand that my monthly plan will end on {when || 'the end of my paid period'} and that I will be billed pay-as-you-go on the terms above after that.</span>
              </label>
            </>
          )}
          {request.isError && <p role="alert" className="text-sm text-danger" data-testid="model-transition-error">{errorText}</p>}
          <DialogFooter>
            <Button type="button" variant="outline" className="min-h-11" onClick={close}>{toMonthly ? 'Stay on pay-as-you-go' : 'Keep my monthly plan'}</Button>
            <Button type="button" className="min-h-11" disabled={!consent || request.isPending || (toMonthly ? !chosen : !terms)} onClick={() => request.mutate()} data-testid="model-transition-confirm">
              {request.isPending && <Loader2 className="h-4 w-4 animate-spin" aria-hidden="true" />}{toMonthly ? 'Confirm and start' : 'Confirm the switch'}
            </Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>
    </Card>
  );
}
