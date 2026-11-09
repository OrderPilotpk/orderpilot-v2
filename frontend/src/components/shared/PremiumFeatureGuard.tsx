import { useState } from 'react';
import { Lock } from 'lucide-react';
import { Button } from '../ui/button';
import { Card } from '../ui/card';
import { useAccessStatus } from '../../hooks/useAccessStatus';
import { useWorkspaceStore } from '../../store/workspace.store';
import { PREMIUM_FEATURE_LABELS, premiumLockFor, type PremiumFeature, type PremiumLock } from '../../lib/premiumAccess';

const COPY: Record<PremiumLock, string> = {
  not_entitled: 'This feature is not included in your current plan.',
  wallet_paused: 'Premium access is paused. Add verified wallet funds to restore eligible features.',
  unknown: 'We could not confirm your access to this feature right now.',
  unavailable: 'Broadcast campaigns are not available yet. Nothing is sent from this screen.',
};

/** The lock decision for the open restaurant, derived from its own features and access status (never from another restaurant's). */
export function usePremiumLock(feature: PremiumFeature): PremiumLock | null {
  const features = useWorkspaceStore((s) => s.currentWorkspace.features);
  const isSuperAdmin = useWorkspaceStore((s) => Boolean(s.currentUser.is_superadmin));
  const { access } = useAccessStatus();
  return premiumLockFor(feature, features, access, isSuperAdmin);
}

export function PremiumLockedScreen({ feature, lock }: { feature: PremiumFeature; lock: PremiumLock }) {
  const role = useWorkspaceStore((s) => String(s.currentUser.role || '').toLowerCase());
  const { refresh } = useAccessStatus();
  const [retrying, setRetrying] = useState(false);
  const label = PREMIUM_FEATURE_LABELS[feature];
  const canOpenBilling = ['owner', 'manager'].includes(role);

  return (
    <Card className="max-w-xl mx-auto p-6 rounded-2xl border border-slate-200 bg-white text-center space-y-3" data-testid="premium-locked" data-lock={lock}>
      <div className="w-10 h-10 mx-auto rounded-full bg-slate-100 text-slate-500 flex items-center justify-center"><Lock className="w-5 h-5" /></div>
      <h2 className="text-base font-bold text-slate-900">{label} is locked</h2>
      <p className="text-sm text-slate-600">{COPY[lock]}</p>
      {lock === 'wallet_paused' && canOpenBilling && (
        <a href="/settings?tab=billing_usage" className="inline-block px-4 py-2 rounded-xl bg-[#16A34A] text-white text-sm font-semibold hover:bg-[#15803D] transition-colors">
          Add Wallet Funds
        </a>
      )}
      {lock === 'not_entitled' && <p className="text-xs text-slate-500">To ask about plan options, contact OrderPilot support.</p>}
      {lock === 'unknown' && (
        <Button variant="outline" disabled={retrying} onClick={async () => { setRetrying(true); try { await refresh(); } catch { /* stay locked */ } finally { setRetrying(false); } }}>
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
