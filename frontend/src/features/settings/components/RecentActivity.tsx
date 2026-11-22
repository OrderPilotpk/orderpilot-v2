import { useQuery } from '@tanstack/react-query';
import { Activity, Loader2 } from 'lucide-react';
import { Button } from '../../../components/ui/button';
import { Card } from '../../../components/ui/card';
import { useWorkspaceStore } from '../../../store/workspace.store';
import { walletBillingApi } from '../api/walletBillingApi';
import { mergeActivity, unsettledClaims } from './activityModel';
import { ActivityRow } from './ActivityRow';

// Kept for existing imports; the definitions live with the activity model and row.
export { unsettledClaims } from './activityModel';
export { claimAmountText, claimCaption, claimLabel } from './ActivityRow';

/** How many of the latest entries the main page shows; the rest is one click away. */
export const RECENT_LIMIT = 5;

/**
 * Recent activity: the latest few entries as ONE feed, newest first by the time each event happened (wallet transactions by their
 * ledger time, top-up requests by when they were submitted or rejected). A verified top-up is only its "Money added" ledger credit.
 */
export function RecentActivity({ onViewAll }: { onViewAll: () => void }) {
  const workspaceId = useWorkspaceStore((s) => s.currentWorkspace.id);
  const timezone = useWorkspaceStore((s) => s.currentWorkspace.timezone);
  const ledger = useQuery({ queryKey: ['wallet-ledger', workspaceId, 'all', 1], queryFn: () => walletBillingApi.getTransactions(1, 'all'), enabled: Boolean(workspaceId), staleTime: 15_000 });
  const claims = useQuery({ queryKey: ['wallet-topups', workspaceId], queryFn: () => walletBillingApi.getTopUps(1), enabled: Boolean(workspaceId) });

  const items = mergeActivity(ledger.data?.data ?? [], unsettledClaims(claims.data?.data)).slice(0, RECENT_LIMIT);
  const loading = ledger.isLoading || claims.isLoading;
  const empty = ledger.isSuccess && claims.isSuccess && items.length === 0;

  return (
    <Card className="p-5 sm:p-6 space-y-3 flex flex-col" data-testid="recent-activity" aria-label="Recent activity">
      <div className="flex items-center justify-between gap-2">
        <h2 className="text-base font-semibold text-slate-900 flex items-center gap-2">
          <span className="rounded-xl bg-emerald-50 text-[#16A34A] border border-emerald-200/60 p-2" aria-hidden="true"><Activity className="w-4 h-4" /></span>
          Recent activity
        </h2>
        <Button variant="outline" size="sm" onClick={onViewAll} data-testid="view-all-activity">View all activity</Button>
      </div>
      {loading && <p className="text-xs text-slate-500 flex items-center gap-2" data-testid="ledger-loading"><Loader2 className="w-3.5 h-3.5 animate-spin" aria-hidden="true" /> Loading recent activity…</p>}
      {ledger.isError && (
        <div role="status" className="flex flex-wrap items-center gap-2 text-xs text-red-700" data-testid="ledger-error">
          <span>Your recent activity could not be loaded.</span>
          <Button variant="outline" size="sm" onClick={() => ledger.refetch()}>Retry activity</Button>
        </div>
      )}
      {claims.isError && !ledger.isError && (
        <div role="status" className="flex flex-wrap items-center gap-2 text-xs text-amber-900" data-testid="requests-error">
          <span>Your top-up requests could not be loaded, so pending top-ups may be missing from this list.</span>
          <Button variant="outline" size="sm" onClick={() => claims.refetch()}>Retry</Button>
        </div>
      )}
      {empty && (
        <div className="flex-1 flex flex-col items-center justify-center gap-2 py-8 text-center" data-testid="ledger-empty">
          <span className="rounded-full bg-slate-50 border border-slate-200 p-3 text-slate-400" aria-hidden="true"><Activity className="w-5 h-5" /></span>
          <p className="text-sm font-medium text-slate-700">No wallet activity yet</p>
          <p className="text-xs text-slate-500 max-w-xs">Money you add and commissions charged will appear here.</p>
        </div>
      )}
      {items.length > 0 && (
        <ul className="divide-y divide-slate-100" aria-label="Recent wallet activity">
          {items.map((item) => <ActivityRow key={item.key} item={item} timezone={timezone} />)}
        </ul>
      )}
    </Card>
  );
}
