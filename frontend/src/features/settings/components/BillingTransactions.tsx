import { useState } from 'react';
import { useQuery } from '@tanstack/react-query';
import { Loader2 } from 'lucide-react';
import { Badge } from '../../../components/ui/badge';
import { Button } from '../../../components/ui/button';
import { Card } from '../../../components/ui/card';
import { useWorkspaceStore } from '../../../store/workspace.store';
import { walletBillingApi, type WalletLedgerKind, type WalletTopUp } from '../api/walletBillingApi';
import { billingSummaryApi, billingSummaryKey } from '../api/billingSummaryApi';
import { formatInZone } from '../../../lib/billingDisplay';
import { claimEventTime, mergeActivity, unsettledClaims } from './activityModel';
import { ActivityRow, claimAmountText } from './ActivityRow';

type View = WalletLedgerKind | 'requests';

/** The filters every restaurant needs. Held money is part of "All"; Add-ons is offered only to restaurants that can buy or have bought one. */
const VIEWS: Array<{ key: View; label: string }> = [
  { key: 'all', label: 'All' },
  { key: 'topups', label: 'Money added' },
  { key: 'commissions', label: 'Charges & refunds' },
  { key: 'requests', label: 'Top-up requests' },
];
const ADDONS_VIEW: { key: View; label: string } = { key: 'addons', label: 'Add-ons' };

const METHOD_LABELS: Record<string, string> = { bank_transfer: 'Bank Transfer', easypaisa: 'EasyPaisa', jazzcash: 'JazzCash', raast: 'Raast' };

const STATUS: Record<string, { label: string; variant: 'warning' | 'success' | 'danger' | 'secondary' }> = {
  pending_verification: { label: 'Awaiting verification', variant: 'warning' },
  verified: { label: 'Added to wallet', variant: 'success' },
  rejected: { label: 'Rejected', variant: 'danger' },
  reversed: { label: 'Reversed', variant: 'secondary' },
};

function Pager({ page, lastPage, onPage, label }: { page: number; lastPage: number; onPage: (p: number) => void; label: string }) {
  if (lastPage <= 1) return null;
  return (
    <nav className="flex items-center justify-between gap-2 pt-3 text-xs text-slate-600" aria-label={label}>
      <Button variant="outline" size="sm" onClick={() => onPage(page - 1)} disabled={page <= 1}>Previous</Button>
      <span>Page {page} of {lastPage}</span>
      <Button variant="outline" size="sm" onClick={() => onPage(page + 1)} disabled={page >= lastPage}>Next</Button>
    </nav>
  );
}

/**
 * All wallet activity, in ONE list ordered newest first by the time each event happened. A transaction appears once: a verified
 * top-up is its "Money added" ledger credit (which also carries the request's status, reference and payment proof); requests that are
 * not wallet money (awaiting verification, rejected) are placed in the first page by their own time; the "Top-up requests" view lists
 * every request, whatever its status, with proof and its own pages. Read-only; the server scopes everything to this restaurant and
 * authorizes every proof download.
 */
export function BillingTransactions() {
  const workspaceId = useWorkspaceStore((s) => s.currentWorkspace.id);
  const timezone = useWorkspaceStore((s) => s.currentWorkspace.timezone);
  const [view, setView] = useState<View>('all');
  const [page, setPage] = useState(1);
  const [claimsPage, setClaimsPage] = useState(1);
  const [proofState, setProofState] = useState<Record<string, 'loading' | 'error'>>({});

  const ledgerKind: WalletLedgerKind = view === 'requests' ? 'all' : view;
  const ledger = useQuery({
    queryKey: ['wallet-ledger', workspaceId, ledgerKind, page],
    queryFn: () => walletBillingApi.getTransactions(page, ledgerKind),
    enabled: Boolean(workspaceId) && view !== 'requests',
    staleTime: 15_000,
  });
  const claims = useQuery({
    queryKey: claimsPage === 1 ? ['wallet-topups', workspaceId] : ['wallet-topups', workspaceId, claimsPage],
    queryFn: () => walletBillingApi.getTopUps(claimsPage),
    enabled: Boolean(workspaceId),
  });
  // The latest requests (page 1): they enrich ledger credits with their request's status and proof, and supply the not-yet-money requests.
  const latestClaims = useQuery({ queryKey: ['wallet-topups', workspaceId], queryFn: () => walletBillingApi.getTopUps(1), enabled: Boolean(workspaceId) });
  const snapshot = useQuery({ queryKey: billingSummaryKey(workspaceId), queryFn: billingSummaryApi.get, enabled: Boolean(workspaceId), staleTime: 60_000 });
  const showAddons = Boolean(snapshot.data && (snapshot.data.addon_purchases_enabled || snapshot.data.addon_periods.length > 0)) || view === 'addons';
  const views = showAddons ? [...VIEWS.slice(0, 3), ADDONS_VIEW, VIEWS[3]] : VIEWS;
  const claimById = new Map((latestClaims.data?.data ?? []).map((c) => [c.id, c] as const));

  const openProof = async (topUp: WalletTopUp) => {
    setProofState((s) => ({ ...s, [topUp.id]: 'loading' }));
    try {
      const blob = await walletBillingApi.getTopUpProof(topUp.id);
      const url = URL.createObjectURL(blob);
      const opened = window.open(url, '_blank', 'noopener');
      if (!opened) {
        const link = document.createElement('a');
        link.href = url;
        link.download = `top-up-proof-${topUp.reference || topUp.id}`;
        link.click();
      }
      window.setTimeout(() => URL.revokeObjectURL(url), 60_000);
      setProofState((s) => { const next = { ...s }; delete next[topUp.id]; return next; });
    } catch {
      setProofState((s) => ({ ...s, [topUp.id]: 'error' }));
    }
  };

  const proofButton = (t: WalletTopUp) => (
    t.has_proof === true ? (
      <Button variant="outline" size="sm" onClick={() => openProof(t)} disabled={proofState[t.id] === 'loading'} aria-label={`View proof for top-up ${t.reference}`}>
        {proofState[t.id] === 'loading' ? 'Opening…' : 'View proof'}
      </Button>
    ) : null
  );
  const proofMissing = (t: WalletTopUp) => (proofState[t.id] === 'error' ? <p className="text-xs text-red-700" role="status" data-testid="proof-unavailable">The proof file is not available.</p> : null);

  const rows = ledger.data?.data ?? [];
  const history = claims.data?.data ?? [];

  // Requests that are not wallet money sit among the ledger rows of the FIRST page by their own time. When the ledger has more pages,
  // a request older than the oldest row of this page is not squeezed in out of order; it stays in the "Top-up requests" view (hinted).
  const moreLedgerPages = (ledger.data?.meta.last_page ?? 1) > 1;
  const oldestRow = rows.reduce((min, r) => Math.min(min, Date.parse(r.created_at ?? '') || Infinity), Infinity);
  const candidates = (view === 'all' || view === 'topups') && page === 1 ? unsettledClaims(latestClaims.data?.data) : [];
  const waiting = candidates.filter((c) => !moreLedgerPages || claimEventTime(c) >= oldestRow);
  const olderHidden = candidates.length - waiting.length;
  const feed = mergeActivity(rows, waiting);

  return (
    <div className="space-y-4" data-testid="billing-transactions">
      <Card className="p-4 sm:p-5 space-y-4">
        <div className="flex flex-wrap gap-2" role="group" aria-label="Filter wallet activity">
          {views.map((k) => (
            <button
              key={k.key}
              type="button"
              aria-pressed={view === k.key}
              onClick={() => { setView(k.key); setPage(1); }}
              className={`text-sm px-3.5 py-2 min-h-10 rounded-full border font-medium transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-emerald-500/40 ${view === k.key ? 'bg-slate-900 text-white border-slate-900' : 'bg-white text-slate-700 border-slate-200 hover:bg-slate-50'}`}
            >
              {k.label}
            </button>
          ))}
        </div>

        {view !== 'requests' && (
          <>
            {ledger.isLoading && <p className="text-xs text-slate-500 flex items-center gap-2" data-testid="ledger-loading"><Loader2 className="w-3.5 h-3.5 animate-spin" aria-hidden="true" /> Loading wallet activity…</p>}
            {ledger.isError && (
              <div role="status" className="flex flex-wrap items-center gap-2 text-xs text-red-700" data-testid="ledger-error">
                <span>Your wallet activity could not be loaded.</span>
                <Button variant="outline" size="sm" onClick={() => ledger.refetch()}>Retry activity</Button>
              </div>
            )}
            {latestClaims.isError && (
              <p role="status" className="text-xs text-amber-900" data-testid="requests-error">Your top-up requests could not be loaded, so pending top-ups may be missing from this list.</p>
            )}
            {ledger.isSuccess && feed.length === 0 && <p className="text-sm text-slate-500 py-6 text-center" data-testid="ledger-empty">No wallet activity of this kind yet.</p>}
            {feed.length > 0 && (
              <ul className="divide-y divide-slate-100" aria-label="Wallet activity">
                {feed.map((item) => {
                  if (item.source === 'claim') {
                    const status = STATUS[item.claim.status];
                    return (
                      <ActivityRow
                        key={item.key} item={item} timezone={timezone}
                        extra={(
                          <div className="flex flex-wrap items-center gap-2 pt-1.5" data-testid="topup-row" data-status={item.claim.status}>
                            <Badge variant={status.variant} className="whitespace-nowrap">{status.label}</Badge>
                            <span className="text-xs text-slate-500">via {METHOD_LABELS[item.claim.payment_method] ?? item.claim.payment_method}</span>
                            {proofButton(item.claim)}
                            {proofMissing(item.claim)}
                          </div>
                        )}
                      />
                    );
                  }
                  const row = item.row;
                  const request = row.type === 'credit' && row.source_type === 'wallet_topup' ? claimById.get(row.source_id) : undefined;
                  const status = request ? (STATUS[request.status] ?? STATUS.verified) : null;
                  return (
                    <ActivityRow
                      key={item.key} item={item} timezone={timezone}
                      extra={request && status ? (
                        <div className="flex flex-wrap items-center gap-2 pt-1.5" data-testid="request-detail">
                          <Badge variant={status.variant} className="whitespace-nowrap">{status.label}</Badge>
                          {proofButton(request)}
                          {proofMissing(request)}
                        </div>
                      ) : null}
                    />
                  );
                })}
              </ul>
            )}
            {olderHidden > 0 && (
              <p className="text-xs text-slate-500" data-testid="older-requests-hint">
                {olderHidden} older top-up request{olderHidden === 1 ? ' is' : 's are'} not shown here. See them under Top-up requests.
              </p>
            )}
            <Pager page={ledger.data?.meta.current_page ?? page} lastPage={ledger.data?.meta.last_page ?? 1} onPage={setPage} label="Wallet activity pages" />
          </>
        )}

        {view === 'requests' && (
          <>
            {claims.isError && <p className="text-xs text-red-700" role="status">The top-up requests could not be loaded. Use Refresh on the previous page to try again.</p>}
            {!claims.isError && claims.isSuccess && history.length === 0 && <p className="text-sm text-slate-500 py-6 text-center">No top-ups yet.</p>}
            <ul className="divide-y divide-slate-100" aria-label="Top-up requests">
              {history.map((t) => {
                const status = STATUS[t.status] ?? { label: t.status, variant: 'secondary' as const };
                return (
                  <li key={t.id} className="py-3 flex flex-wrap items-center justify-between gap-2 text-sm" data-testid="topup-row" data-status={t.status}>
                    <div className="min-w-0 break-words">
                      <p className="font-medium text-slate-900" data-testid="claim-amount">{claimAmountText(t)} <span className="text-xs text-slate-500">via {METHOD_LABELS[t.payment_method] ?? t.payment_method} · {t.reference}</span></p>
                      <p className="text-xs text-slate-500">{formatInZone(t.submitted_at, timezone)}</p>
                      {t.status === 'rejected' && t.rejection_reason && <p className="text-xs text-red-700">{t.rejection_reason}</p>}
                      {t.status === 'reversed' && t.reversal_reason && <p className="text-xs text-slate-600">{t.reversal_reason}</p>}
                      {t.status === 'pending_verification' && <p className="text-xs text-slate-500">Not yet added to your wallet.</p>}
                      {t.status === 'rejected' && <p className="text-xs text-slate-500">Not added to wallet.</p>}
                      {proofMissing(t)}
                    </div>
                    <div className="flex items-center gap-2">
                      {proofButton(t)}
                      <Badge variant={status.variant} className="whitespace-nowrap">{status.label}</Badge>
                    </div>
                  </li>
                );
              })}
            </ul>
            <Pager page={claims.data?.meta.current_page ?? claimsPage} lastPage={claims.data?.meta.last_page ?? 1} onPage={setClaimsPage} label="Top-up history pages" />
          </>
        )}
      </Card>
    </div>
  );
}
