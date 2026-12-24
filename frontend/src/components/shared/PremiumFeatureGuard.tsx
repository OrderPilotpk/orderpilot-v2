import { useState } from 'react';
import { Link } from 'react-router-dom';
import { Lock } from 'lucide-react';
import { Button } from '../ui/button';
import { workspaceApi } from '../../api/workspace.api';
import { selectCurrentAccess, useWorkspaceStore } from '../../store/workspace.store';
import { MONTHLY_LOCK_COPY, isMonthlyAccess, monthlyLockFor } from '../../lib/monthlyShell';
import { UnlockPlans } from './UnlockPlans';
import { PREMIUM_FEATURE_LABELS, premiumLockFor, type PremiumFeature, type PremiumLock } from '../../lib/premiumAccess';

const COPY: Record<PremiumLock, string> = {
  not_entitled: 'This feature is not included in your current plan.',
  not_purchased: 'This feature is a paid add-on that is not active for your restaurant.',
  administratively_denied: 'OrderPilot has turned this feature off for your restaurant.',
  unknown: 'We could not confirm your access to this feature right now.',
  unavailable: 'Broadcast campaigns are coming soon and are not available yet. Nothing is sent from this screen.',
};

/** The lock decision for the open restaurant, from the feature flags Laravel reported for it (never another restaurant's). */
export function usePremiumLock(feature: PremiumFeature): PremiumLock | null {
  const features = useWorkspaceStore((s) => s.currentWorkspace.features);
  const entitlements = useWorkspaceStore((s) => s.currentWorkspace.entitlements);
  const isSuperAdmin = useWorkspaceStore((s) => Boolean(s.currentUser.is_superadmin));
  return premiumLockFor(feature, features, isSuperAdmin, entitlements);
}

export function PremiumLockedScreen({ feature, lock }: { feature: PremiumFeature; lock: PremiumLock }) {
  const setWorkspace = useWorkspaceStore((s) => s.setWorkspace);
  const workspaceId = useWorkspaceStore((s) => s.currentWorkspace.id);
  const [retrying, setRetrying] = useState(false);
  const label = PREMIUM_FEATURE_LABELS[feature];
  const monthly = isMonthlyAccess(useWorkspaceStore(selectCurrentAccess));
  const entitlement = useWorkspaceStore((s) => s.currentWorkspace.entitlements?.[feature]);

  // Re-read the workspace (it carries the feature flags); apply it only if the same restaurant is still open.
  const retry = async () => {
    setRetrying(true);
    try {
      const ws = await workspaceApi.getWorkspace();
      if (useWorkspaceStore.getState().currentWorkspace.id === workspaceId) setWorkspace(ws);
    } catch {
      /* stay locked */
    } finally {
      setRetrying(false);
    }
  };

  // A monthly restaurant has no wallet and no add-on shop: the reason Laravel reported (not in the plan, subscription inactive,
  // account not operational, switched off by OrderPilot) is said as it is, and the wallet wording never appears.
  if (monthly) {
    const reason = lock === 'unknown' ? 'unknown' : (monthlyLockFor(entitlement) ?? 'not_in_plan');
    const inactive = reason === 'subscription_inactive';
    return (
      <section className="mx-auto w-full max-w-3xl space-y-4 rounded-xl border border-line bg-paper p-5 sm:p-8" data-testid="premium-locked" data-lock={lock} data-monthly-reason={reason} aria-labelledby="premium-locked-title">
        <div className="flex items-start gap-3 sm:gap-4">
          <span className="flex h-11 w-11 shrink-0 items-center justify-center rounded-xl bg-accent-soft text-accent-strong" aria-hidden="true"><Lock className="h-5 w-5" /></span>
          <div className="min-w-0 space-y-1">
            <h2 id="premium-locked-title" className="text-xl font-semibold text-ink sm:text-2xl">
              {reason === 'unavailable' ? `${label} is not available` : `${label} is locked`}
            </h2>
            <p className="text-base text-ink-muted">{MONTHLY_LOCK_COPY[reason]}</p>
          </div>
        </div>
        {inactive && <Link to="/billing" className="inline-flex min-h-11 items-center rounded-lg bg-accent px-3 text-sm font-semibold text-accent-on hover:bg-accent-strong focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-accent focus-visible:ring-offset-2">Open billing</Link>}
        {reason === 'not_in_plan' && <UnlockPlans feature={feature} showPlans />}
        {(reason === 'admin_switch' || reason === 'account_not_operational') && <p className="text-sm text-ink-muted">To ask about this, contact OrderPilot support.</p>}
        {reason === 'unknown' && (
          <Button variant="outline" disabled={retrying} onClick={retry} className="h-11">
            Try again
          </Button>
        )}
        <p className="border-t border-line pt-3 text-sm text-ink-muted">
          {inactive ? 'You can still sign in, use billing and payment, and read your inbox.' : 'Everything else in your plan is not affected.'}
        </p>
      </section>
    );
  }

  return (
    <section
      className="mx-auto max-w-xl space-y-3 rounded-xl border border-line bg-paper p-6"
      data-testid="premium-locked"
      data-lock={lock}
      aria-labelledby="premium-locked-title"
    >
      <h2 id="premium-locked-title" className="flex items-center gap-2 text-lg font-semibold text-ink">
        <Lock className="h-4 w-4 shrink-0 text-ink-muted" aria-hidden="true" />
        {lock === 'unavailable' ? `${label} is coming soon` : `${label} is locked`}
      </h2>
      <p className="text-base text-ink">{COPY[lock]}</p>
      {(lock === 'not_entitled' || lock === 'administratively_denied') && <p className="text-sm text-ink-muted">To ask about this, contact OrderPilot support.</p>}
      {lock === 'not_purchased' && <p className="text-sm text-ink-muted">Add-on purchases are not open yet. Nothing is charged to your wallet.</p>}
      {lock === 'unknown' && (
        <Button variant="outline" disabled={retrying} onClick={retry} className="h-11">
          Try again
        </Button>
      )}
      <p className="border-t border-line pt-3 text-sm text-ink-muted">Your orders, inbox and QR/Web ordering are not affected.</p>
    </section>
  );
}

/**
 * Renders its children only when the feature is available. While locked, the children are never mounted, so none of their
 * queries run and no restricted data is requested.
 */
export function PremiumFeatureGuard({ feature, children }: { feature: PremiumFeature; children: React.ReactElement }) {
  const lock = usePremiumLock(feature);
  if (lock) return <PremiumLockedScreen feature={feature} lock={lock} />;
  return children;
}
