import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { Button } from '../ui/button';
import { useWorkspaceStore } from '../../store/workspace.store';
import { subscriptionBillingApi, type RecommendedPlan } from '../../features/billing/subscription/subscriptionBillingApi';
import { formatPrice } from '../../features/superadmin/finance/plans/planLogic';
import { PREMIUM_FEATURE_BENEFITS, type PremiumFeature } from '../../lib/premiumAccess';

/**
 * Shown under a locked feature of a monthly restaurant whose plan simply does not include it: what the feature gives, and the published
 * plans that unlock it (read from the live published plans, so a new package appears here by itself). The owner may ask for one; the
 * request changes nothing by itself: OrderPilot decides and the move happens at the next renewal.
 */
export function UnlockPlans({ feature }: { feature: PremiumFeature }) {
  const workspaceId = useWorkspaceStore((s) => s.currentWorkspace.id);
  const role = String(useWorkspaceStore((s) => s.currentUser?.role) || '').toLowerCase();
  const isOwner = role === 'owner';
  const queryClient = useQueryClient();
  const key = ['feature-recommendations', workspaceId, feature];
  const recs = useQuery({ queryKey: key, queryFn: () => subscriptionBillingApi.getRecommendations(feature), enabled: Boolean(workspaceId), staleTime: 60_000, retry: false });
  const ask = useMutation({
    mutationFn: (planVersionId: string) => subscriptionBillingApi.requestUpgrade(feature, planVersionId),
    onSuccess: () => queryClient.invalidateQueries({ queryKey: key }),
  });
  const withdraw = useMutation({
    mutationFn: (id: string) => subscriptionBillingApi.withdrawUpgrade(id),
    onSuccess: () => queryClient.invalidateQueries({ queryKey: key }),
  });

  const benefits = PREMIUM_FEATURE_BENEFITS[feature] ?? [];
  const plans: RecommendedPlan[] = recs.data?.plans ?? [];
  const pending = recs.data?.pending_request ?? null;

  return (
    <div className="space-y-3" data-testid="unlock-plans">
      {benefits.length > 0 && (
        <ul className="list-disc space-y-1 pl-5 text-sm text-ink" data-testid="feature-benefits">
          {benefits.map((b) => <li key={b}>{b}</li>)}
        </ul>
      )}
      {plans.length > 0 && (
        <div className="space-y-2" data-testid="recommended-plans">
          <h3 className="text-sm font-semibold text-ink">Plans that include this</h3>
          <ul className="space-y-2">
            {plans.map((p) => (
              <li key={p.plan_version_id} className="flex flex-wrap items-center justify-between gap-2 rounded-lg border border-line p-3" data-testid={`recommended-${p.slug}`}>
                <span>
                  <span className="block text-sm font-semibold text-ink">{p.name}</span>
                  <span className="block text-sm text-ink-muted">{formatPrice(p.price.amount_minor)} per month</span>
                </span>
                {p.is_current ? (
                  <span className="text-sm text-ink-muted">Your current plan</span>
                ) : pending?.plan_version_id === p.plan_version_id ? (
                  <span className="text-sm text-ink-muted" role="status">Request sent</span>
                ) : isOwner ? (
                  <Button variant="outline" className="h-11" disabled={ask.isPending || pending !== null} onClick={() => ask.mutate(p.plan_version_id)}>Ask for this plan</Button>
                ) : null}
              </li>
            ))}
          </ul>
          {pending && (
            <p className="text-sm text-ink-muted" role="status" data-testid="upgrade-pending">
              Your request is with OrderPilot. A plan change starts at your next renewal; nothing is charged until you pay the new invoice.
              {isOwner && <> <button type="button" className="underline" onClick={() => withdraw.mutate(pending.id)}>Withdraw the request</button></>}
            </p>
          )}
          {!isOwner && <p className="text-sm text-ink-muted">Only the restaurant owner can ask for a plan change.</p>}
          {ask.isError && <p className="text-sm text-danger" role="alert">We could not send the request. Please try again.</p>}
        </div>
      )}
    </div>
  );
}
