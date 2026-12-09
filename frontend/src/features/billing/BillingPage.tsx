import { Navigate } from 'react-router-dom';
import { useWorkspaceStore } from '../../store/workspace.store';
import { BillingModeSwitch } from '../settings/components/BillingModeSwitch';
import { useAccessStatus } from '../../hooks/useAccessStatus';
import { useInAppShell } from '../../components/layout/appShellContext';

/**
 * Wallet & Billing: the restaurant's own billing page (previously a tab inside Settings). Owners and managers only, exactly as the
 * Settings tab was; anyone else is sent to the dashboard. The page itself decides which screen the restaurant gets (wallet PAYG, or
 * a short retirement message for any restaurant not on pay-as-you-go) from the verified billing mode.
 */
export function BillingPage() {
  const inAppShell = useInAppShell();
  const { access } = useAccessStatus();
  const monthly = access?.billing_mode === 'monthly';
  const role = String(useWorkspaceStore((s) => s.currentUser?.role) || '').toLowerCase();
  if (role !== 'owner' && role !== 'manager') return <Navigate to="/dashboard" replace />;

  return (
    <div className={inAppShell ? 'w-full space-y-4' : 'w-full space-y-6'} data-testid="billing-page">
      {!inAppShell && (
        <header className="space-y-1">
          <h1 className="text-2xl sm:text-3xl font-bold tracking-tight text-ink">{monthly ? 'Billing' : 'Wallet & Billing'}</h1>
          <p className="text-sm text-ink-muted">{monthly ? 'Your subscription, invoices and payments.' : 'Manage your wallet and understand your charges.'}</p>
        </header>
      )}
      <BillingModeSwitch />
    </div>
  );
}
