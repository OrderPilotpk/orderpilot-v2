import { useCallback, useEffect, useRef, useState } from 'react';
import { useInRouterContext, useSearchParams } from 'react-router-dom';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { Eye, Loader2, Search, ShieldCheck } from 'lucide-react';
import { toast } from 'sonner';
import { Badge } from '../../../components/ui/badge';
import { Button } from '../../../components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '../../../components/ui/dialog';
import { Input } from '../../../components/ui/input';
import { Sheet, SheetContent, SheetDescription, SheetHeader, SheetTitle } from '../../../components/ui/sheet';
import { formatPkrMinor } from '../../settings/api/walletBillingApi';
import { commercialBillingAdminApi, type WalletTopUpClaim, type WalletTopUpStatus } from '../api/commercialBillingAdminApi';
import { FinanceSectionHeader } from './FinanceSectionHeader';
import { TOPUP_METHODS, TopUpRestaurantPicker } from './TopUpRestaurantPicker';
import { WalletPositionStrip } from './WalletPositionStrip';

const STATUSES: Array<[WalletTopUpStatus, string]> = [
  ['pending_verification', 'Pending'],
  ['verified', 'Verified'],
  ['rejected', 'Rejected'],
  ['reversed', 'Reversed'],
];

const statusLabel = (value: WalletTopUpStatus) => STATUSES.find(([key]) => key === value)?.[1] ?? value;
const date = (value: string | null) => (value ? new Date(value).toLocaleString() : '—');
const method = (value: string) => value.replace('_', ' ');
const amount = (claim: Pick<WalletTopUpClaim, 'amount_minor' | 'currency'>) =>
  claim.currency === 'PKR' ? formatPkrMinor(claim.amount_minor) : `${claim.currency} ${(claim.amount_minor / 100).toFixed(2)}`;

/**
 * Prepaid wallet top-up claims. Verifying, rejecting and reversing only call the existing SuperAdmin endpoints: the server credits
 * the wallet (once), and this screen never changes a balance itself. Uploaded proof is evidence, never an automatic confirmation.
 */
function FinanceWalletTopUpsContent({
  businessIdParam,
  clearBusinessFilter,
  setBusinessFilter,
}: {
  businessIdParam?: string;
  clearBusinessFilter?: () => void;
  /** Writes the restaurant filter (the business_id URL parameter). Absent outside a router, where the picker is hidden. */
  setBusinessFilter?: (id: string | undefined) => void;
} = {}) {
  const queryClient = useQueryClient();
  const [search, setSearch] = useState('');
  // The general queue opens on claims that need checking; a restaurant's view opens on its whole history (every status).
  const [status, setStatus] = useState<WalletTopUpStatus | ''>(businessIdParam ? '' : 'pending_verification');
  const [methodFilter, setMethodFilter] = useState('');
  const [page, setPage] = useState(1);
  const [selectedId, setSelectedId] = useState<string | null>(null);
  const [verifyOpen, setVerifyOpen] = useState(false);
  const [fundsConfirmed, setFundsConfirmed] = useState(false);
  const [reasonMode, setReasonMode] = useState<'reject' | 'reverse' | null>(null);
  const [reason, setReason] = useState('');
  const [proof, setProof] = useState<{ id: string; url: string } | null>(null);
  const [proofError, setProofError] = useState<string | null>(null);
  const [proofLoading, setProofLoading] = useState(false);
  const proofUrlRef = useRef<string | null>(null);
  const proofRequestRef = useRef(0);
  const selectedRef = useRef<string | null>(null);
  // One financial action at a time: set synchronously, so even two clicks in the same tick send a single request.
  const actionLock = useRef(false);

  const clearProof = useCallback(() => {
    proofRequestRef.current += 1;
    if (proofUrlRef.current) URL.revokeObjectURL(proofUrlRef.current);
    proofUrlRef.current = null;
    setProof(null);
    setProofError(null);
    setProofLoading(false);
  }, []);

  const select = useCallback((id: string) => {
    selectedRef.current = id;
    clearProof();
    setSelectedId(id);
  }, [clearProof]);

  const close = useCallback(() => {
    selectedRef.current = null;
    clearProof();
    setSelectedId(null);
    setVerifyOpen(false);
    setReasonMode(null);
  }, [clearProof]);

  useEffect(() => () => clearProof(), [clearProof]);
  // Arriving at another restaurant while mounted (e.g. browser history) shows that restaurant's full history from page 1.
  // Any open review, proof preview and verify/reject/reverse dialog belongs to the previous scope, so it is closed: a claim
  // from one restaurant must never stay actionable under another restaurant's filter.
  const lastBusinessId = useRef(businessIdParam);
  useEffect(() => {
    if (lastBusinessId.current === businessIdParam) return;
    lastBusinessId.current = businessIdParam;
    close();
    if (businessIdParam) setStatus('');
  }, [businessIdParam, close]);
  useEffect(() => { setPage(1); }, [search, status, methodFilter, businessIdParam]);

  const filters = { page, per_page: 20, business_id: businessIdParam, status: status || undefined, payment_method: methodFilter || undefined, search: search.trim() || undefined };
  const list = useQuery({
    queryKey: ['finance-wallet-topups', filters],
    queryFn: () => commercialBillingAdminApi.walletTopUps(filters),
    staleTime: 0,
    refetchOnMount: 'always',
    refetchOnWindowFocus: true,
  });
  const selected = useQuery({ queryKey: ['finance-wallet-topup', selectedId], queryFn: () => commercialBillingAdminApi.walletTopUp(selectedId!), enabled: !!selectedId });
  const claim = selected.data;

  // After any decision the list, the open claim and the pending count in the notifications are all re-read from the server.
  const refresh = () => {
    queryClient.invalidateQueries({ queryKey: ['finance-wallet-topups'] });
    queryClient.invalidateQueries({ queryKey: ['finance-wallet-topup', selectedId] });
    queryClient.invalidateQueries({ queryKey: ['admin-notifications'] });
  };

  const verify = useMutation({
    mutationFn: () => commercialBillingAdminApi.verifyWalletTopUp(claim!.id),
    onSuccess: () => { toast.success('Top-up verified. The wallet was credited.'); setVerifyOpen(false); setFundsConfirmed(false); refresh(); },
    // Typically a 422 because another admin already processed the claim: show the server's message and re-read the real state.
    onError: (error: Error) => { toast.error(error.message); refresh(); },
    onSettled: () => { actionLock.current = false; },
  });

  const decide = useMutation({
    mutationFn: () => reasonMode === 'reject'
      ? commercialBillingAdminApi.rejectWalletTopUp(claim!.id, reason.trim())
      : commercialBillingAdminApi.reverseWalletTopUp(claim!.id, reason.trim()),
    onSuccess: () => { toast.success(reasonMode === 'reject' ? 'Top-up rejected. Nothing was credited.' : 'Verification reversed.'); setReasonMode(null); setReason(''); refresh(); },
    onError: (error: Error) => { toast.error(error.message); refresh(); },
    onSettled: () => { actionLock.current = false; },
  });

  const run = (mutation: { mutate: () => void; isPending: boolean }) => {
    if (actionLock.current || mutation.isPending) return;
    actionLock.current = true;
    mutation.mutate();
  };

  const viewProof = async () => {
    if (!claim || proofLoading) return;
    const id = claim.id;
    const requestId = ++proofRequestRef.current;
    if (proofUrlRef.current) URL.revokeObjectURL(proofUrlRef.current);
    proofUrlRef.current = null;
    setProof(null);
    setProofError(null);
    setProofLoading(true);
    try {
      const url = URL.createObjectURL(await commercialBillingAdminApi.walletTopUpProof(id));
      if (requestId !== proofRequestRef.current || selectedRef.current !== id) {
        URL.revokeObjectURL(url);
        return;
      }
      proofUrlRef.current = url;
      setProof({ id, url });
    } catch (error) {
      if (requestId === proofRequestRef.current && selectedRef.current === id) {
        setProofError(error instanceof Error ? error.message : 'Proof could not be loaded.');
      }
    } finally {
      if (requestId === proofRequestRef.current) setProofLoading(false);
    }
  };

  const rows = list.data?.data ?? [];
  const filteredName = businessIdParam ? rows.find((row) => row.business_id === businessIdParam)?.business_name : undefined;
  const emptyMessage = businessIdParam
    ? (status === 'pending_verification' ? 'No pending top-ups for this restaurant.' : 'No wallet top-ups found for this restaurant.')
    : (status === 'pending_verification' ? 'No wallet top-ups need checking.' : 'No wallet top-ups found.');

  return (
    <div className="space-y-5" data-testid="wallet-topups">
      <FinanceSectionHeader
        title="Wallets & Top-ups"
        purpose="Restaurants ask to add money to their wallet. Check the money arrived in OrderPilot's account, then verify. A top-up is the restaurant's money, never OrderPilot revenue."
        actions={(
          <div role="group" aria-label="Top-up view" className="inline-flex rounded-lg border border-line p-0.5">
            <button type="button" aria-pressed={status === 'pending_verification'} onClick={() => setStatus('pending_verification')} data-testid="topups-view-pending"
              className={`rounded-lg px-3 py-1.5 text-sm font-medium ${status === 'pending_verification' ? 'bg-slate-900 text-white' : 'text-ink-muted hover:bg-counter'}`}>Needs review</button>
            <button type="button" aria-pressed={status !== 'pending_verification'} onClick={() => setStatus('')} data-testid="topups-view-history"
              className={`rounded-lg px-3 py-1.5 text-sm font-medium ${status !== 'pending_verification' ? 'bg-slate-900 text-white' : 'text-ink-muted hover:bg-counter'}`}>History</button>
          </div>
        )}
      />
      <WalletPositionStrip />
      <p className="flex gap-2 rounded-xl border border-warning/30 bg-warning-soft p-3 text-xs text-warning">
        <ShieldCheck className="h-4 w-4 shrink-0" />Submitted proof is evidence only. Verify only after confirming the money in OrderPilot&apos;s receiving account.
      </p>

      {businessIdParam && (
        <div className="flex items-center justify-between gap-3 rounded-xl border border-blue-200 bg-blue-50 px-4 py-2.5 text-xs text-blue-900" data-testid="topups-business-filter">
          <div className="flex flex-wrap items-center gap-2">
            <span className="font-semibold">Filtered for restaurant:</span>
            {filteredName && <span className="font-semibold">{filteredName}</span>}
            <code className="rounded bg-blue-100 px-1.5 py-0.5 font-mono">{businessIdParam}</code>
            <span className="text-blue-800">This list shows claims, not wallet totals. The live balance is on the restaurant&apos;s Wallet tab.</span>
          </div>
          {clearBusinessFilter && (
            <Button type="button" size="sm" variant="ghost" onClick={clearBusinessFilter} className="min-h-11 sm:min-h-0 sm:h-6 shrink-0 text-xs text-blue-700 hover:bg-blue-100">
              Clear filter
            </Button>
          )}
        </div>
      )}

      <div className="flex flex-wrap gap-2 rounded-2xl border bg-paper p-3">
        <div className="relative min-w-52 flex-1">
          <Search className="absolute left-3 top-3 h-4 w-4 text-ink-subtle" />
          <Input aria-label="Search top-ups" value={search} onChange={(event) => setSearch(event.target.value)} className="pl-9" placeholder="Transaction reference" />
        </div>
        <select aria-label="Filter top-up status" value={status} onChange={(event) => setStatus(event.target.value as WalletTopUpStatus | '')} className="rounded-xl border px-3 text-sm">
          <option value="">All statuses</option>
          {STATUSES.map(([id, label]) => <option key={id} value={id}>{label}</option>)}
        </select>
        <select aria-label="Filter top-up payment method" value={methodFilter} onChange={(event) => setMethodFilter(event.target.value)} className="rounded-xl border px-3 text-sm">
          <option value="">All methods</option>
          {TOPUP_METHODS.map((id) => <option key={id} value={id}>{id.replace("_", " ")}</option>)}
        </select>
        {setBusinessFilter && <TopUpRestaurantPicker selectedId={businessIdParam} selectedName={filteredName} onPick={setBusinessFilter} />}
        {(search || status || methodFilter || businessIdParam) && (
          <Button type="button" variant="ghost" size="sm" className="self-center text-xs" data-testid="topups-clear-filters"
            onClick={() => { setSearch(''); setStatus(''); setMethodFilter(''); setBusinessFilter?.(undefined); }}>Clear all filters</Button>
        )}
      </div>

      <section className="overflow-x-auto rounded-2xl border bg-paper">
        <table className="w-full text-sm">
          <thead className="bg-counter text-left text-xs text-ink-muted">
            <tr>{['Restaurant', 'Amount', 'Method', 'Reference', 'Submitted', 'Status', 'Action'].map((header) => <th className={`p-2 font-semibold sm:p-4 ${header === 'Method' || header === 'Reference' || header === 'Submitted' ? 'max-xl:hidden' : ''}`} key={header}>{header}</th>)}</tr>
          </thead>
          <tbody>
            {list.isLoading ? (
              <tr><td colSpan={7} className="p-8 text-center"><Loader2 className="mx-auto animate-spin" aria-label="Loading top-ups" /></td></tr>
            ) : list.isError ? (
              <tr><td colSpan={7} className="p-8 text-center">Wallet top-ups could not be loaded. <button className="underline" onClick={() => list.refetch()}>Try again</button></td></tr>
            ) : rows.length ? rows.map((row) => (
              <tr key={row.id} className="border-t hover:bg-counter max-xl:cursor-pointer" data-testid="topup-claim-row" onClick={(event) => { if (!(event.target as HTMLElement).closest('button')) select(row.id); }}>
                <td className="p-2 font-medium sm:p-4">{row.business_name || 'Restaurant'}</td>
                <td className="p-2 sm:p-4">{amount(row)}</td>
                <td className="p-4 capitalize max-xl:hidden">{method(row.payment_method)}</td>
                <td className="p-4 max-xl:hidden">{row.reference || '—'}</td>
                <td className="p-4 text-xs max-xl:hidden">{date(row.submitted_at)}</td>
                <td className="p-2 sm:p-4"><StatusBadge value={row.status} /></td>
                <td className="p-2 sm:p-4"><Button size="sm" variant="outline" onClick={() => select(row.id)}>Review</Button></td>
              </tr>
            )) : (
              <tr><td colSpan={7} className="p-8 text-center text-ink-muted">{emptyMessage}</td></tr>
            )}
          </tbody>
        </table>
      </section>

      <div className="flex justify-end gap-2 text-sm">
        <Button variant="outline" size="sm" disabled={page === 1} onClick={() => setPage(page - 1)}>Previous</Button>
        <span className="py-2">Page {list.data?.meta.current_page || 1} of {list.data?.meta.last_page || 1}</span>
        <Button variant="outline" size="sm" disabled={!list.data || page >= list.data.meta.last_page} onClick={() => setPage(page + 1)}>Next</Button>
      </div>

      <Sheet open={!!selectedId} onOpenChange={(open) => !open && close()}>
        <SheetContent className="overflow-y-auto">
          <SheetHeader>
            <SheetTitle>Top-up review</SheetTitle>
            <SheetDescription>{claim?.business_name || 'Loading top-up details'}</SheetDescription>
          </SheetHeader>
          {selected.isLoading ? <Loader2 className="mt-8 animate-spin" aria-label="Loading top-up" /> : selected.isError ? (
            <p className="mt-6 text-sm text-danger">This top-up could not be loaded.</p>
          ) : claim && (
            <div className="space-y-5 pt-5">
              <div className="grid grid-cols-2 gap-3 text-sm">
                <Info label="Restaurant" value={claim.business_name} />
                <Info label="Amount" value={amount(claim)} />
                <Info label="Status" value={statusLabel(claim.status)} />
                <Info label="Method" value={method(claim.payment_method)} />
                <Info label="Reference" value={claim.reference || '—'} />
                <Info label="Submitted" value={date(claim.submitted_at)} />
                <Info label="Notes" value={claim.notes || 'None'} />
              </div>
              <History claim={claim} />
              <section>
                <h3 className="font-semibold">Proof</h3>
                {claim.has_proof ? (
                  <div className="mt-2 rounded-xl border p-3 text-sm">
                    <Button size="sm" variant="outline" onClick={viewProof} disabled={proofLoading}>
                      <Eye className="mr-1 h-4 w-4" />{proofLoading ? 'Loading proof…' : 'View Proof'}
                    </Button>
                    {proofError && <p className="mt-2 text-xs text-danger" role="alert">{proofError}</p>}
                    {proof?.id === claim.id && (
                      <div className="mt-3 h-72 overflow-hidden rounded border">
                        {claim.proof_mime_type === 'application/pdf'
                          ? <iframe title="Payment proof preview" src={proof.url} className="h-full w-full" />
                          : <img src={proof.url} alt="Payment proof" className="h-full w-full object-contain" />}
                      </div>
                    )}
                    <p className="mt-2 text-xs text-warning">Evidence only — confirm against the receiving account.</p>
                  </div>
                ) : <p className="text-sm text-ink-muted">No proof attached.</p>}
              </section>
              {claim.status === 'pending_verification' && (
                <div className="flex gap-2">
                  <Button onClick={() => { setFundsConfirmed(false); setVerifyOpen(true); }}>Verify Payment</Button>
                  <Button variant="destructive" onClick={() => { setReason(''); setReasonMode('reject'); }}>Reject</Button>
                </div>
              )}
              {claim.status === 'verified' && <Button variant="destructive" onClick={() => { setReason(''); setReasonMode('reverse'); }}>Reverse Verification</Button>}
            </div>
          )}
        </SheetContent>
      </Sheet>

      <Dialog open={verifyOpen} onOpenChange={(open) => !verify.isPending && setVerifyOpen(open)}>
        <DialogContent>
          <DialogHeader>
            <DialogTitle>Verify wallet top-up</DialogTitle>
            <DialogDescription>
              {claim ? `${claim.business_name} · ${amount(claim)} · ${method(claim.payment_method)}${claim.reference ? ` · Ref ${claim.reference}` : ''}` : ''}
            </DialogDescription>
          </DialogHeader>
          <p className="rounded-xl border border-warning/30 bg-warning-soft p-3 text-xs text-warning">
            The uploaded proof alone is not confirmation of payment. Verifying credits the restaurant&apos;s wallet and cannot be repeated for this claim.
          </p>
          <label className="flex items-start gap-2 text-sm">
            <input type="checkbox" className="mt-1" checked={fundsConfirmed} onChange={(event) => setFundsConfirmed(event.target.checked)} aria-label="I confirmed the funds were received" />
            <span>I confirmed that {claim ? amount(claim) : 'this amount'} was actually received in OrderPilot&apos;s receiving account.</span>
          </label>
          <DialogFooter>
            <Button variant="outline" onClick={() => setVerifyOpen(false)} disabled={verify.isPending}>Cancel</Button>
            <Button disabled={!fundsConfirmed || verify.isPending || !claim} onClick={() => run(verify)}>
              {verify.isPending ? 'Verifying…' : 'Verify and credit wallet'}
            </Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>

      <Dialog open={!!reasonMode} onOpenChange={(open) => !open && !decide.isPending && (setReasonMode(null), setReason(''))}>
        <DialogContent>
          <DialogHeader>
            <DialogTitle>{reasonMode === 'reject' ? 'Reject wallet top-up' : 'Reverse verification'}</DialogTitle>
            <DialogDescription>
              {reasonMode === 'reject'
                ? 'Rejecting does not credit the wallet. The restaurant can submit a new claim if needed.'
                : 'Reversal removes this credit from the wallet through the ledger and may reduce the restaurant’s available balance, including funds held for open orders.'}
            </DialogDescription>
          </DialogHeader>
          <label className="text-sm font-medium">Reason
            <Input value={reason} onChange={(event) => setReason(event.target.value)} aria-label="Reason" maxLength={500} />
          </label>
          <DialogFooter>
            <Button variant="outline" onClick={() => { setReasonMode(null); setReason(''); }} disabled={decide.isPending}>Cancel</Button>
            <Button variant="destructive" disabled={!reason.trim() || decide.isPending} onClick={() => run(decide)}>
              {reasonMode === 'reject' ? 'Reject top-up' : 'Reverse verification'}
            </Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>
    </div>
  );
}

function FinanceWalletTopUpsWithRouter() {
  const [searchParams, setSearchParams] = useSearchParams();
  const businessIdParam = searchParams.get('business_id') || undefined;
  const clearBusinessFilter = () => {
    const next = new URLSearchParams(searchParams);
    next.delete('business_id');
    setSearchParams(next);
  };
  const setBusinessFilter = (id: string | undefined) => {
    const next = new URLSearchParams(searchParams);
    if (id) next.set('business_id', id); else next.delete('business_id');
    setSearchParams(next);
  };
  return <FinanceWalletTopUpsContent businessIdParam={businessIdParam} clearBusinessFilter={clearBusinessFilter} setBusinessFilter={setBusinessFilter} />;
}

export function FinanceWalletTopUps() {
  return useInRouterContext() ? <FinanceWalletTopUpsWithRouter /> : <FinanceWalletTopUpsContent />;
}

function StatusBadge({ value }: { value: WalletTopUpStatus }) {
  return <Badge variant={value === 'verified' ? 'success' : value === 'pending_verification' ? 'warning' : value === 'reversed' ? 'secondary' : 'danger'}>{statusLabel(value)}</Badge>;
}

function Info({ label, value }: { label: string; value: string }) {
  return <div><p className="text-xs text-ink-muted">{label}</p><p className="font-medium capitalize">{value}</p></div>;
}

function History({ claim }: { claim: WalletTopUpClaim }) {
  if (claim.status === 'verified') return <section className="text-sm"><h3 className="font-semibold">Verification history</h3><p>Verified at {date(claim.verified_at)}</p></section>;
  if (claim.status === 'rejected') return <section className="text-sm"><h3 className="font-semibold">Rejection history</h3><p>Rejected at {date(claim.rejected_at)}</p><p className="text-ink-muted">{claim.rejection_reason || 'No reason recorded.'}</p></section>;
  if (claim.status === 'reversed') return <section className="text-sm"><h3 className="font-semibold">Reversal history</h3><p>Verified at {date(claim.verified_at)}</p><p>Reversed at {date(claim.reversed_at)}</p><p className="text-ink-muted">{claim.reversal_reason || 'No reason recorded.'}</p></section>;
  return null;
}
