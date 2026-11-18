import { useQuery } from '@tanstack/react-query';
import { Loader2 } from 'lucide-react';
import { Button } from '../../../components/ui/button';
import { Card } from '../../../components/ui/card';
import { useWorkspaceStore } from '../../../store/workspace.store';
import { formatPkrMinor, walletBillingApi, type WalletTopUp } from '../api/walletBillingApi';
import { formatInZone, ledgerView } from '../../../lib/billingDisplay';

/** How many of the latest entries the main page shows; the rest is one click away. */
export const RECENT_LIMIT = 5;

/**
 * Top-up requests that are NOT in the wallet ledger yet (awaiting verification, or rejected). A verified top-up is already a
 * "Money added" ledger entry, and a reversed one has its own reversal entry, so neither is listed again from the request side:
 * a transaction appears once.
 */
export function unsettledClaims(claims: WalletTopUp[] | undefined): WalletTopUp[] {
  return (claims ?? []).filter((c) => c.status === 'pending_verification' || c.status === 'rejected');
}

export function claimLabel(c: WalletTopUp): { label: string; detail: string } {
  return c.status === 'pending_verification'
    ? { label: 'Top-up awaiting verification', detail: `Reference ${c.reference} · not added to your wallet yet` }
    : { label: 'Top-up rejected', detail: [`Reference ${c.reference}`, c.rejection_reason].filter(Boolean).join(' · ') };
}

/** D. Recent activity: the latest few wallet entries, clearly labelled, with a link to the complete history. */
export function RecentActivity({ onViewAll }: { onViewAll: () => void }) {
  const workspaceId = useWorkspaceStore((s) => s.currentWorkspace.id);
  const timezone = useWorkspaceStore((s) => s.currentWorkspace.timezone);
  const ledger = useQuery({ queryKey: ['wallet-ledger', workspaceId, 'all', 1], queryFn: () => walletBillingApi.getTransactions(1, 'all'), enabled: Boolean(workspaceId), staleTime: 15_000 });
  const claims = useQuery({ queryKey: ['wallet-topups', workspaceId], queryFn: () => walletBillingApi.getTopUps(1), enabled: Boolean(workspaceId) });

  const pending = unsettledClaims(claims.data?.data).slice(0, 3);
  const rows = (ledger.data?.data ?? []).slice(0, Math.max(0, RECENT_LIMIT - pending.length));
  const empty = ledger.isSuccess && claims.isSuccess && rows.length === 0 && pending.length === 0;

  return (
    <Card className="p-4 sm:p-5 rounded-2xl border border-slate-200 bg-white space-y-3" data-testid="recent-activity" aria-label="Recent activity">
      <div className="flex flex-wrap items-center justify-between gap-2">
        <p className="text-base font-semibold text-slate-900">Recent activity</p>
        <Button variant="outline" size="sm" onClick={onViewAll} data-testid="view-all-activity">View all activity</Button>
      </div>
      {(ledger.isLoading || claims.isLoading) && <p className="text-xs text-slate-500 flex items-center gap-2" data-testid="ledger-loading"><Loader2 className="w-3.5 h-3.5 animate-spin" aria-hidden="true" /> Loading recent activity…</p>}
      {ledger.isError && (
        <div role="status" className="flex flex-wrap items-center gap-2 text-xs text-red-700" data-testid="ledger-error">
          <span>Your recent activity could not be loaded.</span>
          <Button variant="outline" size="sm" onClick={() => ledger.refetch()}>Retry activity</Button>
        </div>
      )}
      {empty && <p className="text-xs text-slate-500" data-testid="ledger-empty">No wallet activity yet. Money you add and commissions charged will appear here.</p>}
      {(pending.length > 0 || rows.length > 0) && (
        <ul className="divide-y divide-slate-100" aria-label="Recent wallet activity">
          {pending.map((c) => {
            const view = claimLabel(c);
            return (
              <li key={c.id} className="py-2.5 flex flex-wrap items-start justify-between gap-2 text-sm" data-testid="activity-topup-request" data-status={c.status}>
                <div className="min-w-0">
                  <p className="font-medium text-slate-900">{view.label}</p>
                  <p className="text-xs text-slate-500">{[view.detail, formatInZone(c.submitted_at, timezone)].filter(Boolean).join(' · ')}</p>
                </div>
                <p className="font-semibold text-slate-600 ml-auto">{formatPkrMinor(c.amount_minor)}</p>
              </li>
            );
          })}
          {rows.map((row) => {
            const view = ledgerView(row);
            const amount = view.balanceDelta !== 0 ? (view.balanceDelta > 0 ? `+${formatPkrMinor(view.balanceDelta)}` : formatPkrMinor(view.balanceDelta))
              : view.heldDelta !== 0 ? `${view.heldDelta > 0 ? 'Held' : 'Released'} ${formatPkrMinor(Math.abs(view.heldDelta))}` : formatPkrMinor(0);
            return (
              <li key={row.id} className="py-2.5 flex flex-wrap items-start justify-between gap-2 text-sm" data-testid="ledger-row" data-type={row.type}>
                <div className="min-w-0">
                  <p className="font-medium text-slate-900">{view.label}</p>
                  <p className="text-xs text-slate-500">{[view.detail, formatInZone(row.created_at, timezone)].filter(Boolean).join(' · ')}</p>
                </div>
                <p className={`font-semibold ml-auto ${view.balanceDelta > 0 ? 'text-emerald-700' : 'text-slate-900'}`} data-testid="ledger-amount">{amount}</p>
              </li>
            );
          })}
        </ul>
      )}
    </Card>
  );
}
