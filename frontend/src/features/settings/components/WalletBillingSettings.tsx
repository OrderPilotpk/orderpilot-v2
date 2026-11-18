import { useEffect, useMemo, useRef, useState } from 'react';
import { useSearchParams } from 'react-router-dom';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { AlertCircle, ArrowLeft, CheckCircle2, Loader2, RefreshCw, Upload, Wallet } from 'lucide-react';
import { useWorkspaceStore } from '../../../store/workspace.store';
import { useAccessStatus } from '../../../hooks/useAccessStatus';
import { Button } from '../../../components/ui/button';
import { Card } from '../../../components/ui/card';
import { Input } from '../../../components/ui/input';
import {
  TOPUP_PROOF_ACCEPT,
  decimalToMinor,
  formatPkrMinor,
  validateTopUpProof,
  walletBillingApi,
} from '../api/walletBillingApi';
import { AccountStatusSection, ChargesSection, billingSummaryKey, type BillingSection } from './PaygBillingOverview';
import { BillingTransactions } from './BillingTransactions';
import { BillingWhatsAppUsage } from './BillingWhatsAppUsage';
import { BillingPremiumFeatures } from './BillingPremiumFeatures';
import { RecentActivity } from './RecentActivity';
import { BillingNotices } from './BillingNotices';

const METHOD_LABELS: Record<string, string> = { bank_transfer: 'Bank Transfer', easypaisa: 'EasyPaisa', jazzcash: 'JazzCash', raast: 'Raast' };

const SECONDARY: Record<Exclude<BillingSection, 'overview'>, string> = {
  transactions: 'All wallet activity',
  whatsapp: 'WhatsApp message usage',
  features: 'Your features',
};
const isSection = (value: string | null): value is BillingSection =>
  value === 'overview' || value === 'transactions' || value === 'whatsapp' || value === 'features';

function newKey(): string {
  if (typeof crypto !== 'undefined' && typeof crypto.randomUUID === 'function') return crypto.randomUUID();
  return `topup_${Date.now()}_${Math.random().toString(36).slice(2, 11)}`;
}

function describe(error: unknown): string {
  const message = (error as { message?: string } | null)?.message;
  return message && message.length < 300 ? message : 'The top-up could not be submitted. Please check the details and try again.';
}

/**
 * Wallet & Billing (wallet-funded PAYG). ONE page, no nested tabs: A) free trial / account status, B) wallet with one Add Money
 * action, C) your charges, D) recent activity. The full activity history, WhatsApp usage and the feature list are separate pages reached
 * by a link (?section=) with a way back. Everything is read from Laravel, which enforces every decision; money is added to the wallet
 * only after a SuperAdmin verifies a top-up.
 */
export function WalletBillingSettings() {
  const queryClient = useQueryClient();
  const workspaceId = useWorkspaceStore((s) => s.currentWorkspace.id);
  const role = String(useWorkspaceStore((s) => s.currentUser.role) || '').toLowerCase();
  const canSubmit = role === 'owner';
  const { refresh: refreshAccess } = useAccessStatus();
  const [searchParams, setSearchParams] = useSearchParams();
  const requestedSection = searchParams.get('section');
  const section: BillingSection = isSection(requestedSection) ? requestedSection : 'overview';
  const goTo = (next: BillingSection) => {
    const params = new URLSearchParams(searchParams);
    if (next === 'overview') params.delete('section');
    else params.set('section', next);
    setSearchParams(params, { replace: true });
  };

  const overviewKey = ['wallet-overview', workspaceId];
  const topUpsKey = ['wallet-topups', workspaceId];
  const overview = useQuery({ queryKey: overviewKey, queryFn: walletBillingApi.getOverview, enabled: Boolean(workspaceId) });
  const accounts = useQuery({ queryKey: ['wallet-receiving-accounts', workspaceId], queryFn: walletBillingApi.getReceivingAccounts, enabled: Boolean(workspaceId), staleTime: 60_000 });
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
      await Promise.all([
        overview.refetch(), refreshAccess().catch(() => undefined),
        queryClient.invalidateQueries({ queryKey: topUpsKey }),
        queryClient.invalidateQueries({ queryKey: billingSummaryKey(workspaceId) }),
        queryClient.invalidateQueries({ queryKey: ['wallet-ledger', workspaceId] }),
        queryClient.invalidateQueries({ queryKey: ['whatsapp-usage', workspaceId] }),
      ]);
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
        queryClient.invalidateQueries({ queryKey: ['wallet-ledger', workspaceId] }),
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

  const openTopUp = () => {
    setSubmitted(false);
    setOpen(true);
    if (section !== 'overview') goTo('overview');
    window.setTimeout(() => formRef.current?.scrollIntoView?.({ behavior: 'smooth', block: 'start' }), 0);
  };

  // Secondary pages: one level only, with a link back. The main page below has no tabs.
  if (section !== 'overview') {
    return (
      <div className="space-y-4" data-testid="wallet-billing" data-view={section}>
        <button
          type="button" onClick={() => goTo('overview')} data-testid="billing-back"
          className="inline-flex items-center gap-1.5 text-sm font-medium text-[#16A34A] hover:underline focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-emerald-500/40 rounded"
        >
          <ArrowLeft className="w-4 h-4" aria-hidden="true" /> Wallet &amp; Billing
        </button>
        <h2 className="text-lg font-semibold text-slate-900">{SECONDARY[section]}</h2>
        {section === 'transactions' && <BillingTransactions />}
        {section === 'whatsapp' && <BillingWhatsAppUsage />}
        {section === 'features' && <BillingPremiumFeatures />}
      </div>
    );
  }

  const wallet = data.wallet;
  const overdrawn = wallet.balance_minor < 0;

  return (
    <div className="space-y-5" data-testid="wallet-billing" data-view="overview">
      <div className="flex justify-end">
        <Button variant="outline" size="sm" onClick={handleRefresh} disabled={refreshing} aria-label="Refresh wallet">
          <RefreshCw className={`w-3.5 h-3.5 mr-1.5 ${refreshing ? 'animate-spin' : ''}`} aria-hidden="true" /> Refresh
        </Button>
      </div>

      {/* A. Free trial / account status */}
      <AccountStatusSection onAddFunds={openTopUp} canAddFunds={canSubmit && canTopUp} isOwner={canSubmit} />
      <BillingNotices />

      {/* B. Wallet */}
      <Card className="p-5 sm:p-6 rounded-2xl border border-slate-200 bg-white space-y-4" data-testid="wallet-card" aria-label="Wallet">
        <div className="flex flex-wrap items-end justify-between gap-4">
          <div className="space-y-1">
            <p className="text-sm font-semibold text-slate-700 flex items-center gap-2"><Wallet className="w-4 h-4 text-[#16A34A]" aria-hidden="true" /> Wallet balance</p>
            <p className={`text-3xl font-bold ${overdrawn ? 'text-rose-700' : 'text-slate-900'}`} data-testid="wallet-available">{formatPkrMinor(wallet.available_minor)}</p>
            <p className="text-xs text-slate-500">Available to use now</p>
          </div>
          {canSubmit ? (
            <Button size="lg" onClick={() => { setOpen((v) => !v); setSubmitted(false); }} disabled={!canTopUp} data-testid="add-money" aria-expanded={open}>
              Add Money
            </Button>
          ) : (
            <p className="text-xs text-slate-500 max-w-[16rem]" data-testid="owner-only-note">Only the restaurant owner can add money. You can view the wallet and its activity.</p>
          )}
        </div>

        {wallet.reserved_minor > 0 && (
          <p className="text-xs leading-5 text-slate-600" data-testid="wallet-held">
            <strong data-testid="wallet-reserved">{formatPkrMinor(wallet.reserved_minor)}</strong> is held for open orders. It is not spent: it is paid when the order is completed and released if it is cancelled.
          </p>
        )}
        {overdrawn && (
          <p className="text-xs leading-5 rounded-lg border border-amber-200 bg-amber-50 text-amber-900 p-2.5" data-testid="wallet-negative">
            Your balance is below zero after a reversed top-up. New verified top-ups first cover this amount; nothing is charged automatically.
          </p>
        )}
        {data.pending_topups > 0 && (
          <p className="text-xs leading-5 rounded-lg border border-sky-200 bg-sky-50 text-sky-900 p-2.5" data-testid="pending-claims-link">
            {data.pending_topups} top-up{data.pending_topups === 1 ? ' is' : 's are'} waiting for verification and not part of your balance yet.{' '}
            <button type="button" className="font-semibold underline" onClick={() => goTo('transactions')}>See status</button>
          </p>
        )}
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
            <CheckCircle2 className="w-4 h-4 shrink-0 mt-0.5" aria-hidden="true" />
            <span>Top-up submitted for verification. Wallet funds will be added only after approval.</span>
          </div>
        )}

        <div ref={formRef} />
        {canSubmit && open && canTopUp && (
          <form onSubmit={handleSubmit} className="space-y-5 border-t border-slate-100 pt-4" aria-label="Add wallet funds" data-testid="add-money-form">
            <fieldset className="space-y-2">
              <legend className="text-sm font-semibold text-slate-900"><span className="text-[#16A34A]">1.</span> How much do you want to add?</legend>
              <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
                <label className="text-xs font-medium text-slate-700 space-y-1">
                  Amount (PKR)
                  <Input inputMode="decimal" value={amount} onChange={(e) => setAmount(e.target.value)} placeholder={String(Math.ceil(minimumMinor / 100))} aria-label="Amount in PKR" />
                </label>
                <label className="text-xs font-medium text-slate-700 space-y-1">
                  Payment method
                  <select className="w-full h-10 rounded-lg border border-slate-200 bg-white px-3 text-sm" value={selectedMethod} onChange={(e) => setMethod(e.target.value)} aria-label="Payment method">
                    {methods.map((m) => <option key={m} value={m}>{METHOD_LABELS[m] ?? m}</option>)}
                  </select>
                </label>
              </div>
              <p className="text-xs text-slate-500">Minimum top-up {formatPkrMinor(minimumMinor)}.</p>
            </fieldset>

            <fieldset className="space-y-2">
              <legend className="text-sm font-semibold text-slate-900"><span className="text-[#16A34A]">2.</span> Send the money</legend>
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
              <p className="text-xs text-slate-500">Keep the payment receipt or a screenshot. You will upload it in the next step.</p>
            </fieldset>

            <fieldset className="space-y-2">
              <legend className="text-sm font-semibold text-slate-900"><span className="text-[#16A34A]">3.</span> Confirm your payment</legend>
              <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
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
            </fieldset>

            {formError && (
              <div role="alert" className="flex items-start gap-2 text-xs rounded-xl border border-red-200 bg-red-50 text-red-800 p-3">
                <AlertCircle className="w-4 h-4 shrink-0 mt-0.5" aria-hidden="true" /><span>{formError}</span>
              </div>
            )}
            <div className="flex flex-wrap items-center justify-between gap-2">
              <p className="text-xs text-slate-500">Your balance updates after OrderPilot verifies the payment.</p>
              <div className="flex gap-2">
                <Button type="button" variant="outline" onClick={() => setOpen(false)}>Cancel</Button>
                <Button type="submit" disabled={submit.isPending || !canTopUp}>
                  {submit.isPending ? <Loader2 className="w-3.5 h-3.5 mr-1.5 animate-spin" aria-hidden="true" /> : <Upload className="w-3.5 h-3.5 mr-1.5" aria-hidden="true" />}
                  Submit top-up
                </Button>
              </div>
            </div>
          </form>
        )}
      </Card>

      {/* C. Your charges */}
      <ChargesSection />

      {/* D. Recent activity */}
      <RecentActivity onViewAll={() => goTo('transactions')} />

      {/* Secondary pages: only a quiet link each. */}
      <p className="text-xs text-slate-500 flex flex-wrap gap-x-4 gap-y-1" data-testid="billing-more">
        <span>More:</span>
        <button type="button" className="font-medium text-[#16A34A] hover:underline" onClick={() => goTo('whatsapp')}>WhatsApp message usage</button>
        <button type="button" className="font-medium text-[#16A34A] hover:underline" onClick={() => goTo('features')}>Your features</button>
      </p>
    </div>
  );
}
