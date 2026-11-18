import { Navigate } from 'react-router-dom';
import { useWorkspaceStore } from '../../store/workspace.store';
import { BillingModeSwitch } from '../settings/components/BillingModeSwitch';

/**
 * Wallet & Billing: the restaurant's own billing page (previously a tab inside Settings). Owners and managers only, exactly as the
 * Settings tab was; anyone else is sent to the dashboard. The page itself decides which screen the restaurant gets (wallet PAYG, or
 * the legacy weekly statements for existing weekly restaurants) from the verified billing mode.
 */
export function BillingPage() {
  const role = String(useWorkspaceStore((s) => s.currentUser?.role) || '').toLowerCase();
  if (role !== 'owner' && role !== 'manager') return <Navigate to="/dashboard" replace />;

  return (
    <div className="max-w-4xl mx-auto space-y-5" data-testid="billing-page">
      <header className="space-y-1">
        <h1 className="text-xl font-bold text-slate-900">Wallet &amp; Billing</h1>
        <p className="text-sm text-slate-500">Your free trial, wallet balance, charges and recent activity in one place.</p>
      </header>
      <BillingModeSwitch />
    </div>
  );
}
