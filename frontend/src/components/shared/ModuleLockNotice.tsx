import { Link } from 'react-router-dom';
import { Lock } from 'lucide-react';
import { selectCurrentAccess, useWorkspaceStore } from '../../store/workspace.store';
import { MONTHLY_LOCK_COPY, isMonthlyAccess, monthlyLockFor } from '../../lib/monthlyShell';
import { PREMIUM_FEATURE_LABELS, premiumLockFor, type PremiumFeature } from '../../lib/premiumAccess';
import { UnlockPlans } from './UnlockPlans';

/**
 * A non-blocking notice for a commercial module that a MONTHLY restaurant does not have (plan exclusion, expired subscription, switched
 * off by OrderPilot, not available). The rest of the page, and everything already stored, stays usable; only the module's own actions are
 * refused by the server. Plan exclusions show the benefits and the published plans that unlock it. Renders nothing when the module is open
 * (and for PAYG / weekly restaurants, which have no plan).
 */
export function ModuleLockNotice({ feature }: { feature: PremiumFeature }) {
  const monthly = isMonthlyAccess(useWorkspaceStore(selectCurrentAccess));
  const features = useWorkspaceStore((s) => s.currentWorkspace.features);
  const entitlements = useWorkspaceStore((s) => s.currentWorkspace.entitlements);
  const isSuperAdmin = useWorkspaceStore((s) => Boolean(s.currentUser?.is_superadmin));
  const lock = premiumLockFor(feature, features, isSuperAdmin, entitlements);
  if (!monthly || lock === null) return null;

  const reason = lock === 'unknown' ? 'unknown' : (monthlyLockFor(entitlements?.[feature]) ?? 'not_in_plan');
  const label = PREMIUM_FEATURE_LABELS[feature];
  return (
    <section className="space-y-2 rounded-xl border border-line bg-counter p-4" data-testid={`module-lock-${feature}`} data-monthly-reason={reason} aria-label={`${label} is not available`}>
      <h3 className="flex items-center gap-2 text-sm font-semibold text-ink">
        <Lock className="h-4 w-4 shrink-0 text-ink-muted" aria-hidden="true" />
        {reason === 'unavailable' ? `${label} is not available` : `${label} is locked`}
      </h3>
      <p className="text-sm text-ink">{MONTHLY_LOCK_COPY[reason]}</p>
      {reason === 'subscription_inactive' && <Link to="/billing" className="inline-flex min-h-11 items-center text-sm font-semibold text-accent-strong underline">Open billing</Link>}
      {reason === 'not_in_plan' && <UnlockPlans feature={feature} />}
      <p className="text-xs text-ink-muted">What is already stored stays readable. Your orders and the rest of your plan are not affected.</p>
    </section>
  );
}
