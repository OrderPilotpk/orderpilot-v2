import { useState } from 'react';
import { useQuery } from '@tanstack/react-query';
import { CheckCircle2, Sparkles } from 'lucide-react';
import { Badge } from '../ui/badge';
import { Button } from '../ui/button';
import { useWorkspaceStore } from '../../store/workspace.store';
import { PREMIUM_FEATURE_BENEFITS, type PremiumFeature } from '../../lib/premiumAccess';
import { subscriptionBillingApi } from '../../features/billing/subscription/subscriptionBillingApi';
import { formatPrice } from '../../features/superadmin/finance/plans/planLogic';
import { ChangePlanDialog } from './ChangePlanDialog';

/**
 * The body of a locked feature of a monthly restaurant whose plan simply does not include it: what the feature gives, the published plans
 * that include it (read live, cheapest first, so a new package appears by itself) and a Change plan button for the full comparison.
 * Choosing a plan is a request OrderPilot decides; the move happens at the next renewal and nothing is charged now.
 */
export function UnlockPlans({ feature, showPlans = false }: { feature: PremiumFeature; showPlans?: boolean }) {
  const [open, setOpen] = useState(false);
  const workspaceId = useWorkspaceStore((s) => s.currentWorkspace.id);
  const benefits = PREMIUM_FEATURE_BENEFITS[feature] ?? [];
  const recs = useQuery({ queryKey: ['feature-recommendations', workspaceId, feature], queryFn: () => subscriptionBillingApi.getRecommendations(feature), enabled: showPlans && Boolean(workspaceId), staleTime: 30_000, retry: false });
  const eligible = (recs.data?.plans ?? []).filter((p) => !p.is_current).slice(0, 3);

  return (
    <div className="space-y-5" data-testid="unlock-plans">
      {benefits.length > 0 && (
        <ul className="space-y-2 text-sm text-ink" data-testid="feature-benefits">
          {benefits.map((b) => (
            <li key={b} className="flex items-start gap-2"><CheckCircle2 className="mt-0.5 h-4 w-4 shrink-0 text-accent" aria-hidden="true" /><span>{b}</span></li>
          ))}
        </ul>
      )}
      {eligible.length > 0 && (
        <div className="space-y-2" data-testid="eligible-plans">
          <p className="text-sm font-semibold text-ink">Plans that include this</p>
          <ul className="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
            {eligible.map((p, i) => (
              <li key={p.plan_version_id} className="flex flex-col gap-1 rounded-xl border border-line bg-counter/50 p-3" data-testid={`eligible-plan-${p.slug}`}>
                <span className="flex items-center justify-between gap-2 text-sm font-semibold text-ink">{p.name}{i === 0 && <Badge variant="success">Best value</Badge>}</span>
                <span className="text-ink"><span className="text-xl font-bold tabular-nums">{formatPrice(p.price.amount_minor)}</span> <span className="text-xs text-ink-muted">per month</span></span>
              </li>
            ))}
          </ul>
        </div>
      )}
      <div className="flex flex-wrap items-center gap-3">
        <Button className="min-h-11" onClick={() => setOpen(true)} data-testid="change-plan-open">
          <Sparkles className="h-4 w-4" aria-hidden="true" />
          Change plan
        </Button>
        <span className="text-xs text-ink-muted">Starts at your next renewal. No immediate charge.</span>
      </div>
      <ChangePlanDialog open={open} onOpenChange={setOpen} feature={feature} />
    </div>
  );
}
