import { useState } from 'react';
import { useQuery } from '@tanstack/react-query';
import { Loader2 } from 'lucide-react';
import { Badge } from '../../../components/ui/badge';
import { Button } from '../../../components/ui/button';
import { Card } from '../../../components/ui/card';
import { useWorkspaceStore } from '../../../store/workspace.store';
import { formatPkrMinor, walletBillingApi, type WalletLedgerKind, type WalletTopUp } from '../api/walletBillingApi';
import { formatInZone, ledgerView } from '../../../lib/billingDisplay';
import { claimLabel, unsettledClaims } from './RecentActivity';

type View = WalletLedgerKind | 'requests';

const VIEWS: Array<{ key: View; label: string }> = [
  { key: 'all', label: 'All' },
  { key: 'topups', label: 'Money added' },
  { key: 'commissions', label: 'Commissions & refunds' },
  { key: 'holds', label: 'Held for orders' },
  { key: 'addons', label: 'Add-ons' },
  { key: 'requests', label: 'Top-up requests' },
];

const METHOD_LABELS: Record<string, string> = { bank_transfer: 'Bank Transfer', easypaisa: 'EasyPaisa', jazzcash: 'JazzCash', raast: 'Raast' };

const STATUS: Record<string, { label: string; variant: 'warning' | 'success' | 'danger' | 'secondary' }> = {
  pending_verification: { label: 'Awaiting verification', variant: 'warning' },
  verified: { label: 'Added to wallet', variant: 'success' },
  rejected: { label: 'Rejected', variant: 'danger' },
  reversed: { label: 'Reversed', variant: 'secondary' },
};

/** A signed PKR amount: "+Rs. 500.00" / "-Rs. 25.00" / "Rs. 0.00". */
function signed(minor: number): string {
  return minor > 0 ? `+${formatPkrMinor(minor)}` : formatPkrMinor(minor);
}

function Pager({ page, lastPage, onPage, label }: { page: number; lastPage: number; onPage: (p: number) => void; label: string }) {
  if (lastPage <= 1) return null;
  return (
    <nav className="flex items-center justify-between gap-2 pt-2 text-xs text-slate-600" aria-label={label}>
      <Button variant="outline" size="sm" onClick={() => onPage(page - 1)} disabled={page <= 1}>Previous</Button>
      <span>Page {page} of {lastPage}</span>
      <Button variant="outline" size="sm" onClick={() => onPage(page + 1)} disabled={page >= lastPage}>Next</Button>
    </nav>
  );
}

/**
 * All wallet activity, in ONE list: the restaurant's own wallet ledger (money added, commissions, refunds, holds, add-ons) and its
 * top-up requests, read-only. A transaction appears once: a verified top-up is its "Money added" ledger entry (which also carries the
 * request's status, reference and payment proof); requests that are not in the ledger yet (awaiting verification, rejected) are listed
 * at the top of the first page; the "Top-up requests" view shows every request with its status, reference, proof and its own pages.
 * The server scopes everything to this restaurant and authorizes every proof download.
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
  // The latest requests (page 1), used to enrich ledger entries with their request's status and proof.
  const latestClaims = useQuery({ queryKey: ['wallet-topups', workspaceId], queryFn: () => walletBillingApi.getTopUps(1), enabled: Boolean(workspaceId) });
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

  const rows = ledger.data?.data ?? [];
  const history = claims.data?.data ?? [];
  // Requests not in the ledger are shown on the first page of "All" and "Money added" only.
  const waiting = (view === 'all' || view === 'topups') && page === 1 ? unsettledClaims(latestClaims.data?.data) : [];

  return (
    <div className="space-y-4" data-testid="billing-transactions">
      <Card className="p-4 sm:p-5 rounded-2xl border border-slate-200 bg-white space-y-3">
        <p className="text-xs text-slate-500">Every change to your wallet, newest first. Money held for an open order is not spent; it is released if the order is cancelled. A top-up becomes wallet money only after OrderPilot verifies it.</p>
        <div className="flex flex-wrap gap-2" role="group" aria-label="Filter wallet activity">
          {VIEWS.map((k) => (
            <button
              key={k.key}
              type="button"
              aria-pressed={view === k.key}
              onClick={() => { setView(k.key); setPage(1); }}
              className={`text-xs px-3 py-1.5 rounded-full border transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-emerald-500/40 ${view === k.key ? 'bg-slate-900 text-white border-slate-900' : 'bg-white text-slate-700 border-slate-200 hover:bg-slate-50'}`}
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
            {ledger.isSuccess && rows.length === 0 && waiting.length === 0 && <p className="text-xs text-slate-500" data-testid="ledger-empty">No wallet activity of this kind yet.</p>}
            {(rows.length > 0 || waiting.length > 0) && (
              <ul className="divide-y divide-slate-100" aria-label="Wallet activity">
                {waiting.map((c) => {
                  const v = claimLabel(c);
                  const status = STATUS[c.status];
                  return (
                    <li key={c.id} className="py-2.5 flex flex-wrap items-start justify-between gap-2 text-sm" data-testid="topup-row" data-status={c.status}>
                      <div className="min-w-0">
                        <p className="font-medium text-slate-900">{v.label}</p>
                        <p className="text-xs text-slate-500">{[v.detail, `via ${METHOD_LABELS[c.payment_method] ?? c.payment_method}`, formatInZone(c.submitted_at, timezone)].filter(Boolean).join(' · ')}</p>
                        {proofState[c.id] === 'error' && <p className="text-xs text-red-700" role="status" data-testid="proof-unavailable">The proof file is not available.</p>}
                      </div>
                      <div className="ml-auto flex items-center gap-2">
                        {proofButton(c)}
                        <Badge variant={status.variant}>{status.label}</Badge>
                        <p className="font-semibold text-slate-600">{formatPkrMinor(c.amount_minor)}</p>
                      </div>
                    </li>
                  );
                })}
                {rows.map((row) => {
                  const v = ledgerView(row);
                  const amount = v.balanceDelta !== 0 ? signed(v.balanceDelta) : v.heldDelta !== 0 ? `${v.heldDelta > 0 ? 'Held' : 'Released'} ${formatPkrMinor(Math.abs(v.heldDelta))}` : formatPkrMinor(0);
                  const request = row.type === 'credit' && row.source_type === 'wallet_topup' ? claimById.get(row.source_id) : undefined;
                  return (
                    <li key={row.id} className="py-2.5 flex flex-wrap items-start justify-between gap-2 text-sm" data-testid="ledger-row" data-type={row.type}>
                      <div className="min-w-0">
                        <p className="font-medium text-slate-900">{v.label}</p>
                        <p className="text-xs text-slate-500">{[v.detail, formatInZone(row.created_at, timezone)].filter(Boolean).join(' · ')}</p>
                        {request && proofState[request.id] === 'error' && <p className="text-xs text-red-700" role="status" data-testid="proof-unavailable">The proof file is not available.</p>}
                      </div>
                      <div className="text-right ml-auto space-y-1">
                        <p className={`font-semibold ${v.balanceDelta > 0 ? 'text-emerald-700' : v.balanceDelta < 0 ? 'text-slate-900' : 'text-slate-600'}`} data-testid="ledger-amount">{amount}</p>
                        <p className="text-[11px] text-slate-500">Balance after {formatPkrMinor(row.balance_after_minor)}</p>
                        {request && (
                          <div className="flex items-center justify-end gap-2" data-testid="request-detail">
                            {proofButton(request)}
                            <Badge variant={(STATUS[request.status] ?? STATUS.verified).variant}>{(STATUS[request.status] ?? STATUS.verified).label}</Badge>
                          </div>
                        )}
                      </div>
                    </li>
                  );
                })}
              </ul>
            )}
            <Pager page={ledger.data?.meta.current_page ?? page} lastPage={ledger.data?.meta.last_page ?? 1} onPage={setPage} label="Wallet activity pages" />
          </>
        )}

        {view === 'requests' && (
          <>
            {claims.isError && <p className="text-xs text-red-700" role="status">The top-up requests could not be loaded. Use Refresh on the previous page to try again.</p>}
            {!claims.isError && claims.isSuccess && history.length === 0 && <p className="text-xs text-slate-500">No top-ups yet.</p>}
            <ul className="divide-y divide-slate-100" aria-label="Top-up requests">
              {history.map((t) => {
                const status = STATUS[t.status] ?? { label: t.status, variant: 'secondary' as const };
                const proof = proofState[t.id];
                return (
                  <li key={t.id} className="py-2.5 flex flex-wrap items-center justify-between gap-2 text-sm" data-testid="topup-row" data-status={t.status}>
                    <div className="min-w-0">
                      <p className="font-medium text-slate-900">{formatPkrMinor(t.amount_minor)} <span className="text-xs text-slate-500">via {METHOD_LABELS[t.payment_method] ?? t.payment_method} · {t.reference}</span></p>
                      {t.status === 'rejected' && t.rejection_reason && <p className="text-xs text-red-700">{t.rejection_reason}</p>}
                      {t.status === 'reversed' && t.reversal_reason && <p className="text-xs text-slate-600">{t.reversal_reason}</p>}
                      {t.status === 'pending_verification' && <p className="text-xs text-slate-500">Not yet added to your wallet.</p>}
                      {proof === 'error' && <p className="text-xs text-red-700" role="status" data-testid="proof-unavailable">The proof file is not available.</p>}
                    </div>
                    <div className="flex items-center gap-2">
                      {proofButton(t)}
                      <Badge variant={status.variant}>{status.label}</Badge>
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
