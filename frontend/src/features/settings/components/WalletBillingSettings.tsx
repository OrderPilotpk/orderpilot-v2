import { useEffect, useMemo, useRef, useState } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { AlertCircle, CheckCircle2, Loader2, RefreshCw, Upload, Wallet } from 'lucide-react';
import { useWorkspaceStore } from '../../../store/workspace.store';
import { useAccessStatus } from '../../../hooks/useAccessStatus';
import { Badge } from '../../../components/ui/badge';
import { Button } from '../../../components/ui/button';
import { Card } from '../../../components/ui/card';
import { Input } from '../../../components/ui/input';
import {
  TOPUP_PROOF_ACCEPT,
  decimalToMinor,
  formatPkrMinor,
  validateTopUpProof,
  walletBillingApi,
  type WalletTopUp,
} from '../api/walletBillingApi';
import { billingSummaryApi } from '../api/billingSummaryApi';
import { BILLING_SUMMARY_STALE_MS, PaygBillingOverview, billingSummaryKey } from './PaygBillingOverview';
import { walletNote } from '../../../lib/billingDisplay';

const METHOD_LABELS: Record<string, string> = { bank_transfer: 'Bank Transfer', easypaisa: 'EasyPaisa', jazzcash: 'JazzCash', raast: 'Raast' };

const STATUS: Record<string, { label: string; variant: 'warning' | 'success' | 'danger' | 'secondary' }> = {
  pending_verification: { label: 'Awaiting verification', variant: 'warning' },
  verified: { label: 'Added to wallet', variant: 'success' },
  rejected: { label: 'Rejected', variant: 'danger' },
  reversed: { label: 'Reversed', variant: 'secondary' },
};

function newKey(): string {
  if (typeof crypto !== 'undefined' && typeof crypto.randomUUID === 'function') return crypto.randomUUID();
  return `topup_${Date.now()}_${Math.random().toString(36).slice(2, 11)}`;
}

function describe(error: unknown): string {
  const message = (error as { message?: string } | null)?.message;
  return message && message.length < 300 ? message : 'The top-up could not be submitted. Please check the details and try again.';
}

/** The prepaid wallet: balance, held funds, top-up history and a top-up claim form. Funds are added only after verification. */
export function WalletBillingSettings() {
  const queryClient = useQueryClient();
  const workspaceId = useWorkspaceStore((s) => s.currentWorkspace.id);
  const role = String(useWorkspaceStore((s) => s.currentUser.role) || '').toLowerCase();
  const canSubmit = role === 'owner';
  const { refresh: refreshAccess } = useAccessStatus();

  const overviewKey = ['wallet-overview', workspaceId];
  const topUpsKey = ['wallet-topups', workspaceId];
  const overview = useQuery({ queryKey: overviewKey, queryFn: walletBillingApi.getOverview, enabled: Boolean(workspaceId) });
  const topUps = useQuery({ queryKey: topUpsKey, queryFn: () => walletBillingApi.getTopUps(1), enabled: Boolean(workspaceId) });
  const accounts = useQuery({ queryKey: ['wallet-receiving-accounts', workspaceId], queryFn: walletBillingApi.getReceivingAccounts, enabled: Boolean(workspaceId), staleTime: 60_000 });
  // Phase 8: the same snapshot the overview reads (shared cache): it says what the wallet money means right now.
  const summary = useQuery({ queryKey: billingSummaryKey(workspaceId), queryFn: billingSummaryApi.get, enabled: Boolean(workspaceId), staleTime: BILLING_SUMMARY_STALE_MS });
  const formRef = useRef<HTMLDivElement | null>(null);

  const [open, setOpen] = useState(false);
  const [amount, setAmount] = useState('');
  const [method, setMethod] = useState('');
  const [reference, setReference] = useState('');
  const [notes, setNotes] = useState('');
  const [file, setFile] = useState<File | null>(null);
  const [formError, setFormError] = useState<string | null>(null);
  const [submitted, setSubmitted] = useState(false);
  const [refreshing, setRefreshing] = useState(false);

  // One key per distinct claim: a retry of the same claim reuses it (so the backend can recognise it), an edited claim gets a new one.
  const keyRef = useRef<{ fingerprint: string; key: string } | null>(null);
  const keyFor = (fingerprint: string): string => {
    if (!keyRef.current || keyRef.current.fingerprint !== fingerprint) keyRef.current = { fingerprint, key: newKey() };
    return keyRef.current.key;
  };

  const data = overview.data;
  const minimumMinor = data?.minimum_topup_minor ?? 0;
  // Only what the server says is available, and (once the receiving accounts are loaded) only methods that also have an account to
  // show. Nothing is offered on the strength of a fixed list.
  const methods = useMemo(() => {
    const offered = data?.payment_methods ?? [];
    return accounts.data ? offered.filter((m) => accounts.data!.some((a) => a.method === m)) : offered;
  }, [data, accounts.data]);
  // The first available method by default; a choice that is no longer available is never kept.
  const selectedMethod = methods.includes(method) ? method : (methods[0] ?? '');
  const matchingAccounts = (accounts.data ?? []).filter((a) => a.method === selectedMethod);
  const accountsLoaded = accounts.isSuccess;
  const noMethodsAvailable = Boolean(data) && (data!.payment_methods.length === 0 || (accountsLoaded && methods.length === 0));
  // A top-up can be submitted only when the payment details of the selected method are really loaded and shown.
  const canTopUp = accountsLoaded && methods.length > 0 && selectedMethod !== '' && matchingAccounts.length > 0;
  useEffect(() => {
    if (method && !methods.includes(method)) setMethod('');
  }, [method, methods]);

  const submit = useMutation({
    mutationFn: async () => {
      const amountMinor = decimalToMinor(amount);
      if (amountMinor === null) throw new Error('Enter a valid amount in PKR (up to 2 decimals).');
      if (minimumMinor > 0 && amountMinor < minimumMinor) throw new Error(`The minimum top-up is ${formatPkrMinor(minimumMinor)}.`);
      if (!canTopUp) throw new Error('Top-ups are not available right now because no payment details could be shown for this method.');
      if (!selectedMethod) throw new Error('Choose a payment method.');
      if (!reference.trim()) throw new Error('Enter the transaction reference.');
      const proofError = validateTopUpProof(file);
      if (proofError) throw new Error(proofError);

      const fingerprint = [amountMinor, selectedMethod, reference.trim(), notes.trim(), file!.name, file!.size].join('|');
      return walletBillingApi.submitTopUp({
        amountMinor, paymentMethod: selectedMethod, reference: reference.trim(), notes: notes.trim() || undefined,
        file: file!, idempotencyKey: keyFor(fingerprint),
      });
    },
    onSuccess: async () => {
      keyRef.current = null;
      setSubmitted(true);
      setOpen(false);
      setAmount(''); setReference(''); setNotes(''); setFile(null); setFormError(null);
      // Re-read the wallet and the history. The balance does not move until a SuperAdmin verifies the claim.
      await Promise.all([
        queryClient.invalidateQueries({ queryKey: overviewKey }), queryClient.invalidateQueries({ queryKey: topUpsKey }),
        queryClient.invalidateQueries({ queryKey: billingSummaryKey(workspaceId) }),
      ]);
    },
    onError: (error) => setFormError(describe(error)),
  });

  const handleSubmit = (event: React.FormEvent) => {
    event.preventDefault();
    if (submit.isPending) return;
    setFormError(null);
    setSubmitted(false);
    submit.mutate();
  };

  const handleRefresh = async () => {
    setRefreshing(true);
    try {
      await Promise.all([overview.refetch(), topUps.refetch(), summary.refetch(), refreshAccess().catch(() => undefined)]);
    } finally {
      setRefreshing(false);
    }
  };

  // A SuperAdmin verifies top-ups elsewhere, so the access status behind the shell's wallet warning can be out of date. It is re-read
  // once when this screen opens (or another restaurant's wallet opens) and once each time the owner comes back to this tab, never on a
  // timer. The answer is applied only if the same restaurant is still open (useAccessStatus), and the warning then follows the server:
  // it clears when verified available funds are sufficient and stays while they are not, including funds held for open orders.
  useEffect(() => {
    if (!workspaceId) return;
    refreshAccess().catch(() => undefined);
  }, [workspaceId, refreshAccess]);

  useEffect(() => {
    if (!workspaceId) return;
    const onReturn = () => {
      if (document.visibilityState !== 'visible') return;
      void Promise.all([
        queryClient.invalidateQueries({ queryKey: ['wallet-overview', workspaceId] }),
        queryClient.invalidateQueries({ queryKey: ['wallet-topups', workspaceId] }),
        queryClient.invalidateQueries({ queryKey: billingSummaryKey(workspaceId) }),
        refreshAccess().catch(() => undefined),
      ]);
    };
    document.addEventListener('visibilitychange', onReturn);
    return () => document.removeEventListener('visibilitychange', onReturn);
  }, [workspaceId, queryClient, refreshAccess]);

  if (overview.isLoading) {
    return <div className="py-12 flex justify-center text-slate-400"><Loader2 className="w-5 h-5 animate-spin" aria-label="Loading wallet" /></div>;
  }
  if (overview.isError || !data) {
    return (
      <Card className="p-6 rounded-2xl border border-slate-200 bg-white space-y-3" role="alert">
        <p className="text-sm text-slate-700">Your wallet could not be loaded. Your session is still active.</p>
        <Button variant="outline" onClick={() => overview.refetch()}>Try again</Button>
      </Card>
    );
  }

  const history: WalletTopUp[] = topUps.data?.data ?? [];
  const note = walletNote(summary.data, { balance_minor: data.wallet.balance_minor, reserved_minor: data.wallet.reserved_minor, pending_topups: data.pending_topups });
  const trialActive = summary.data?.trial.state === 'active';
  const openTopUp = () => {
    setSubmitted(false);
    setOpen(true);
    window.setTimeout(() => formRef.current?.scrollIntoView?.({ behavior: 'smooth', block: 'start' }), 0);
  };

  return (
    <div className="space-y-5" data-testid="wallet-billing">
      <PaygBillingOverview onAddFunds={openTopUp} canAddFunds={canSubmit && canTopUp} isOwner={canSubmit} />
      <div className="grid grid-cols-1 sm:grid-cols-3 gap-3">
        <Card className="p-4 rounded-2xl border border-slate-200 bg-white">
          <p className="text-[11px] uppercase tracking-wide text-slate-500">Wallet balance</p>
          <p className="text-xl font-bold text-slate-900" data-testid="wallet-balance">{formatPkrMinor(data.wallet.balance_minor)}</p>
        </Card>
        <Card className="p-4 rounded-2xl border border-slate-200 bg-white">
          <p className="text-[11px] uppercase tracking-wide text-slate-500">Held for open orders</p>
          <p className="text-xl font-bold text-slate-900" data-testid="wallet-reserved">{formatPkrMinor(data.wallet.reserved_minor)}</p>
        </Card>
        <Card className={`p-4 rounded-2xl border ${data.wallet.available_minor > 0 ? 'border-emerald-200 bg-emerald-50/40' : 'border-slate-200 bg-white'}`} data-testid="wallet-available-card">
          <p className={`text-[11px] uppercase tracking-wide ${data.wallet.available_minor > 0 ? 'text-emerald-700' : 'text-slate-500'}`}>{trialActive ? 'Available after your trial' : 'Available'}</p>
          <p className={`text-xl font-bold ${data.wallet.available_minor > 0 ? 'text-emerald-800' : data.wallet.available_minor < 0 ? 'text-rose-700' : 'text-slate-900'}`} data-testid="wallet-available">{formatPkrMinor(data.wallet.available_minor)}</p>
        </Card>
      </div>
      {note && (
        <p className="text-xs leading-5 rounded-xl border border-sky-200 bg-sky-50/60 text-sky-900 p-3" data-testid="wallet-note">{note}</p>
      )}

      <Card className="p-4 sm:p-5 rounded-2xl border border-slate-200 bg-white space-y-3">
        <div className="flex flex-wrap items-center justify-between gap-3">
          <div className="space-y-0.5">
            <p className="text-sm font-semibold text-slate-900 flex items-center gap-2"><Wallet className="w-4 h-4 text-[#16A34A]" /> Prepaid wallet</p>
            <p className="text-xs text-slate-500">
              Minimum top-up {formatPkrMinor(minimumMinor)}. {data.pending_topups > 0 ? `${data.pending_topups} top-up${data.pending_topups === 1 ? '' : 's'} awaiting verification.` : 'No top-ups awaiting verification.'}
            </p>
          </div>
          <div className="flex gap-2">
            <Button variant="outline" onClick={handleRefresh} disabled={refreshing} aria-label="Refresh wallet">
              <RefreshCw className={`w-3.5 h-3.5 mr-1.5 ${refreshing ? 'animate-spin' : ''}`} /> Refresh
            </Button>
            <Button onClick={() => { setOpen((v) => !v); setSubmitted(false); }} disabled={!canSubmit || !canTopUp} title={canSubmit ? undefined : 'Only the owner can add funds'}>
              Add Funds
            </Button>
          </div>
        </div>
        {!canSubmit && <p className="text-xs text-slate-500">Only the restaurant owner can submit a top-up. You can view the wallet and its history.</p>}
        {noMethodsAvailable && (
          <p role="status" data-testid="no-payment-methods" className="text-xs rounded-xl border border-amber-200 bg-amber-50 text-amber-900 p-3">
            No payment methods are currently available. Please contact OrderPilot support.
          </p>
        )}
        {accounts.isError && (
          <div role="alert" className="flex flex-wrap items-center gap-2 text-xs rounded-xl border border-red-200 bg-red-50 text-red-800 p-3">
            <span>The payment account details could not be loaded, so a top-up cannot be submitted right now.</span>
            <Button variant="outline" size="sm" onClick={() => accounts.refetch()}>Try again</Button>
          </div>
        )}
        {submitted && (
          <div role="status" className="flex items-start gap-2 text-xs rounded-xl border border-emerald-200 bg-emerald-50 text-emerald-900 p-3">
            <CheckCircle2 className="w-4 h-4 shrink-0 mt-0.5" />
            <span>Top-up submitted for verification. Wallet funds will be added only after approval.</span>
          </div>
        )}
      </Card>

      <div ref={formRef} />
      {canSubmit && open && canTopUp && (
        <Card className="p-4 sm:p-5 rounded-2xl border border-slate-200 bg-white">
          <form onSubmit={handleSubmit} className="space-y-4" aria-label="Add wallet funds">
            {matchingAccounts.length > 0 && (
              <div className="rounded-xl border border-slate-200 bg-slate-50 p-3 text-xs text-slate-700 space-y-2" data-testid="receiving-accounts">
                <p className="font-semibold">Send your payment to</p>
                {matchingAccounts.map((a) => (
                  <div key={a.id}>
                    <p className="font-medium">{a.label} — {a.account_title}</p>
                    {a.provider_name && <p>{a.provider_name}</p>}
                    {a.account_number && <p>Account: {a.account_number}</p>}
                    {a.iban && <p>IBAN: {a.iban}</p>}
                    {a.raast_id && <p>Raast ID: {a.raast_id}</p>}
                    {a.instructions && <p className="text-slate-500">{a.instructions}</p>}
                  </div>
                ))}
              </div>
            )}
            <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
              <label className="text-xs font-medium text-slate-700 space-y-1">
                Amount (PKR)
                <Input inputMode="decimal" value={amount} onChange={(e) => setAmount(e.target.value)} placeholder={String(Math.ceil(minimumMinor / 100))} aria-label="Amount in PKR" />
              </label>
              <label className="text-xs font-medium text-slate-700 space-y-1">
                Payment method
                <select
                  className="w-full h-10 rounded-lg border border-slate-200 bg-white px-3 text-sm"
                  value={selectedMethod}
                  onChange={(e) => setMethod(e.target.value)}
                  aria-label="Payment method"
                >
                  {methods.map((m) => <option key={m} value={m}>{METHOD_LABELS[m] ?? m}</option>)}
                </select>
              </label>
              <label className="text-xs font-medium text-slate-700 space-y-1">
                Transaction reference
                <Input value={reference} onChange={(e) => setReference(e.target.value)} maxLength={160} aria-label="Transaction reference" />
              </label>
              <label className="text-xs font-medium text-slate-700 space-y-1">
                Payment proof (JPG, PNG, WebP or PDF, max 10 MB)
                <input type="file" accept={TOPUP_PROOF_ACCEPT} onChange={(e) => setFile(e.target.files?.[0] ?? null)} aria-label="Payment proof" className="block w-full text-xs" />
              </label>
            </div>
            <label className="text-xs font-medium text-slate-700 space-y-1 block">
              Notes (optional)
              <Input value={notes} onChange={(e) => setNotes(e.target.value)} maxLength={500} aria-label="Notes" />
            </label>
            {formError && (
              <div role="alert" className="flex items-start gap-2 text-xs rounded-xl border border-red-200 bg-red-50 text-red-800 p-3">
                <AlertCircle className="w-4 h-4 shrink-0 mt-0.5" /><span>{formError}</span>
              </div>
            )}
            <div className="flex justify-end">
              <Button type="submit" disabled={submit.isPending || !canTopUp}>
                {submit.isPending ? <Loader2 className="w-3.5 h-3.5 mr-1.5 animate-spin" /> : <Upload className="w-3.5 h-3.5 mr-1.5" />}
                Submit top-up
              </Button>
            </div>
          </form>
        </Card>
      )}

      <Card className="p-4 sm:p-5 rounded-2xl border border-slate-200 bg-white space-y-3">
        <p className="text-sm font-semibold text-slate-900">Top-up history</p>
        {topUps.isError && <p className="text-xs text-red-700" role="alert">The history could not be loaded. Use Refresh to try again.</p>}
        {!topUps.isError && history.length === 0 && <p className="text-xs text-slate-500">No top-ups yet.</p>}
        <ul className="divide-y divide-slate-100">
          {history.map((t) => {
            const status = STATUS[t.status] ?? { label: t.status, variant: 'secondary' as const };
            return (
              <li key={t.id} className="py-2.5 flex flex-wrap items-center justify-between gap-2 text-sm" data-testid="topup-row">
                <div>
                  <p className="font-medium text-slate-900">{formatPkrMinor(t.amount_minor)} <span className="text-xs text-slate-500">via {METHOD_LABELS[t.payment_method] ?? t.payment_method} · {t.reference}</span></p>
                  {t.status === 'rejected' && t.rejection_reason && <p className="text-xs text-red-700">{t.rejection_reason}</p>}
                  {t.status === 'pending_verification' && <p className="text-xs text-slate-500">Not yet added to your wallet.</p>}
                </div>
                <Badge variant={status.variant}>{status.label}</Badge>
              </li>
            );
          })}
        </ul>
      </Card>
    </div>
  );
}
