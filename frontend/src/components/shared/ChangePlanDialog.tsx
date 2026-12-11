import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { CheckCircle2, Loader2 } from 'lucide-react';
import { Badge } from '../ui/badge';
import { Button } from '../ui/button';
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from '../ui/dialog';
import { useWorkspaceStore } from '../../store/workspace.store';
import { subscriptionBillingApi, type RecommendedPlan } from '../../features/billing/subscription/subscriptionBillingApi';
import { formatPrice } from '../../features/superadmin/finance/plans/planLogic';
import { PREMIUM_FEATURE_LABELS, type PremiumFeature } from '../../lib/premiumAccess';

/** The key the server uses for "any published plan" (a request that is not about one feature). */
export const ANY_PLAN = 'plan_change';

interface Props {
  open: boolean;
  onOpenChange: (open: boolean) => void;
  /** The locked feature the owner came from, if any: plans that include it are marked, and the request says where it came from. */
  feature?: PremiumFeature;
}

/**
 * Change plan: every published plan side by side, from the Billing page and from any locked feature. Choosing one sends OrderPilot a
 * request (the owner only); the move itself is made by OrderPilot at the next renewal, so nothing is charged or switched here.
 */
export function ChangePlanDialog({ open, onOpenChange, feature }: Props) {
  const workspaceId = useWorkspaceStore((s) => s.currentWorkspace.id);
  const role = String(useWorkspaceStore((s) => s.currentUser?.role) || '').toLowerCase();
  const isOwner = role === 'owner';
  const queryClient = useQueryClient();
  const key = ['feature-recommendations', workspaceId, ANY_PLAN];
  const recs = useQuery({ queryKey: key, queryFn: () => subscriptionBillingApi.getRecommendations(ANY_PLAN), enabled: open && Boolean(workspaceId), staleTime: 30_000, retry: false });
  const ask = useMutation({
    mutationFn: (planVersionId: string) => subscriptionBillingApi.requestUpgrade(ANY_PLAN, planVersionId, feature ? `Asked from ${PREMIUM_FEATURE_LABELS[feature]}` : undefined),
    onSuccess: () => queryClient.invalidateQueries({ queryKey: key }),
  });
  const withdraw = useMutation({
    mutationFn: (id: string) => subscriptionBillingApi.withdrawUpgrade(id),
    onSuccess: () => queryClient.invalidateQueries({ queryKey: key }),
  });

  const plans: RecommendedPlan[] = recs.data?.plans ?? [];
  const pending = recs.data?.pending_request ?? null;
  const pendingPlan = pending ? plans.find((p) => p.plan_version_id === pending.plan_version_id) : null;

  return (
    <Dialog open={open} onOpenChange={onOpenChange}>
      <DialogContent className="max-h-[90vh] overflow-y-auto sm:max-w-5xl" data-testid="change-plan-dialog">
        <DialogHeader>
          <DialogTitle>Change your plan</DialogTitle>
          <DialogDescription>Pick the plan that fits. A plan change starts at your next renewal, and nothing is charged until you pay the new invoice.</DialogDescription>
        </DialogHeader>

        {recs.isLoading && <p className="flex items-center gap-2 text-sm text-ink-muted" role="status"><Loader2 className="h-4 w-4 animate-spin" aria-hidden="true" />Loading plans…</p>}
        {recs.isError && <p role="alert" className="rounded-xl border border-danger/30 bg-danger-soft p-3 text-sm text-danger">The plans could not be loaded. Close this window and try again.</p>}
        {!recs.isLoading && !recs.isError && plans.length === 0 && <p className="rounded-xl border border-dashed border-line p-6 text-center text-sm text-ink-muted" data-testid="no-plans">No other plans are published right now.</p>}

        {pending && (
          <p className="rounded-xl border border-line bg-counter p-3 text-sm text-ink" role="status" data-testid="upgrade-pending">
            Your request{pendingPlan ? <> for <strong>{pendingPlan.name}</strong></> : ''} is with OrderPilot. The change starts at your next renewal.
            {isOwner && <> <button type="button" className="font-semibold underline" onClick={() => withdraw.mutate(pending.id)}>Withdraw the request</button></>}
          </p>
        )}

        {plans.length > 0 && (
          <ul className="grid gap-3 md:grid-cols-2 xl:grid-cols-3" data-testid="plan-cards">
            {plans.map((p) => {
              const includesFeature = feature ? p.features.some((f) => f.key === feature) : false;
              const requested = pending?.plan_version_id === p.plan_version_id;
              return (
                <li key={p.plan_version_id} data-testid={`plan-card-${p.slug}`}
                  className={`flex flex-col gap-3 rounded-xl border p-4 ${p.is_current ? 'border-accent bg-accent-soft/40' : 'border-line bg-paper'}`}>
                  <div className="flex items-center justify-between gap-2">
                    <h3 className="text-base font-semibold text-ink">{p.name}</h3>
                    {p.is_current ? <Badge variant="success">Current plan</Badge> : includesFeature ? <Badge variant="neutral">Includes {PREMIUM_FEATURE_LABELS[feature!]}</Badge> : null}
                  </div>
                  <p className="text-ink"><span className="text-3xl font-bold tracking-tight tabular-nums">{formatPrice(p.price.amount_minor)}</span> <span className="text-sm text-ink-muted">per month</span></p>
                  {p.description && <p className="text-sm text-ink-muted">{p.description}</p>}
                  {p.is_current ? (
                    <Button variant="outline" className="min-h-11" disabled>Your current plan</Button>
                  ) : requested ? (
                    <Button variant="outline" className="min-h-11" disabled>Request sent</Button>
                  ) : isOwner ? (
                    <Button className="min-h-11" disabled={ask.isPending || pending !== null} onClick={() => ask.mutate(p.plan_version_id)} data-testid={`choose-${p.slug}`}>
                      {ask.isPending && ask.variables === p.plan_version_id && <Loader2 className="h-4 w-4 animate-spin" aria-hidden="true" />}
                      Choose this plan
                    </Button>
                  ) : null}
                  <ul className="space-y-1.5 border-t border-line pt-3 text-sm text-ink">
                    {p.features.map((f) => (
                      <li key={f.key} className="flex items-start gap-2"><CheckCircle2 className="mt-0.5 h-4 w-4 shrink-0 text-accent" aria-hidden="true" /><span>{f.label}</span></li>
                    ))}
                  </ul>
                </li>
              );
            })}
          </ul>
        )}
        {!isOwner && <p className="text-sm text-ink-muted">Only the restaurant owner can ask for a plan change.</p>}
        {ask.isError && <p className="text-sm text-danger" role="alert">We could not send the request. Please try again.</p>}
      </DialogContent>
    </Dialog>
  );
}
