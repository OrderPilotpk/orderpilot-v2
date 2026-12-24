import { useState } from 'react';
import { useAccessStatus } from '../../../hooks/useAccessStatus';
import { Button } from '../../../components/ui/button';
import { Card } from '../../../components/ui/card';
import { WalletBillingSettings } from './WalletBillingSettings';
import { MonthlyBilling } from '../../billing/subscription/MonthlyBilling';
import { ModelTransitionCard } from '../../billing/subscription/ModelTransitionCard';
import { useWorkspaceStore } from '../../../store/workspace.store';

/**
 * Shows the wallet for a restaurant whose verified billing mode is prepaid (pay-as-you-go), which is every restaurant now: weekly
 * billing has been retired. When the mode is not known, or is not prepaid, it shows no wallet and no payment form, only a plain
 * message (and a retry when the status could not be read), so a top-up can never go to the wrong place.
 */
export function BillingModeSwitch() {
  const { access, refresh } = useAccessStatus();
  const workspaceId = useWorkspaceStore((s) => s.currentWorkspace.id);
  const timezone = useWorkspaceStore((s) => s.currentWorkspace.timezone) || 'Asia/Karachi';
  const isOwner = String(useWorkspaceStore((s) => s.currentUser?.role) || '').toLowerCase() === 'owner';
  const [retrying, setRetrying] = useState(false);
  const [failed, setFailed] = useState(false);

  if (!access) {
    return (
      <Card className="p-6 rounded-2xl border border-line bg-paper space-y-3" role="alert">
        <p className="text-sm text-ink">
          Your billing status is temporarily unavailable.{failed ? ' It could not be refreshed just now.' : ''}
        </p>
        <Button
          variant="outline"
          disabled={retrying}
          onClick={async () => {
            setRetrying(true);
            setFailed(false);
            try {
              await refresh();
            } catch {
              setFailed(true);
            } finally {
              setRetrying(false);
            }
          }}
        >
          Try again
        </Button>
      </Card>
    );
  }

  // A restaurant on a monthly subscription gets the subscription billing page; nothing else about the two branches below changes.
  if (access.billing_mode === 'monthly') return <MonthlyBilling />;

  if (access.billing_mode !== 'prepaid') {
    return (
      <Card className="p-6 rounded-2xl border border-line bg-paper space-y-2" role="status" data-testid="weekly-billing-retired">
        <p className="text-sm font-medium text-ink">Weekly billing has been retired.</p>
        <p className="text-sm text-ink-muted">Your restaurant is not on pay-as-you-go billing yet. Please contact OrderPilot support to be moved to the wallet.</p>
      </Card>
    );
  }

  // A pay-as-you-go owner can also choose a monthly plan (the card shows itself only when the server offers it).
  return (
    <div className="space-y-4">
      <WalletBillingSettings />
      {isOwner && <ModelTransitionCard workspaceId={workspaceId} timezone={timezone} />}
    </div>
  );
}
