import { useState } from 'react';
import { Lock } from 'lucide-react';
import { Button } from '../ui/button';
import { Card } from '../ui/card';
import { workspaceApi } from '../../api/workspace.api';
import { useWorkspaceStore } from '../../store/workspace.store';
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

  return (
    <Card className="max-w-xl mx-auto p-6 rounded-2xl border border-slate-200 bg-white text-center space-y-3" data-testid="premium-locked" data-lock={lock}>
      <div className="w-10 h-10 mx-auto rounded-full bg-slate-100 text-slate-500 flex items-center justify-center"><Lock className="w-5 h-5" /></div>
      <h2 className="text-base font-bold text-slate-900">{lock === 'unavailable' ? `${label} is coming soon` : `${label} is locked`}</h2>
      <p className="text-sm text-slate-600">{COPY[lock]}</p>
      {(lock === 'not_entitled' || lock === 'administratively_denied') && <p className="text-xs text-slate-500">To ask about this, contact OrderPilot support.</p>}
      {lock === 'not_purchased' && <p className="text-xs text-slate-500">Add-on purchases are not open yet. Nothing is charged to your wallet.</p>}
      {lock === 'unknown' && (
        <Button variant="outline" disabled={retrying} onClick={retry}>
          Try again
        </Button>
      )}
      <p className="text-xs text-slate-500">Your orders, inbox and QR/Web ordering are not affected.</p>
    </Card>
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
