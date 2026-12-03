import { useEffect, useMemo, useRef, useState } from 'react';
import { useSearchParams } from 'react-router-dom';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import { ArrowLeft, Clock, Loader2, Plus, RefreshCw, Wallet } from 'lucide-react';
import { useWorkspaceStore } from '../../../store/workspace.store';
import { useAccessStatus } from '../../../hooks/useAccessStatus';
import { Button } from '../../../components/ui/button';
import { Card } from '../../../components/ui/card';
import { formatPkrMinor, walletBillingApi } from '../api/walletBillingApi';
import { AccountAlerts, ChargesSection, TrialCard, billingSummaryKey, useBillingSnapshot, type BillingSection } from './PaygBillingOverview';
import { aiOrdersView, chargesOtherChannels } from '../../../lib/billingDisplay';
import { BillingTransactions } from './BillingTransactions';
import { BillingWhatsAppUsage } from './BillingWhatsAppUsage';
import { BillingPremiumFeatures } from './BillingPremiumFeatures';
import { RecentActivity } from './RecentActivity';
import { BillingNotices } from './BillingNotices';
import { AddMoneyDialog } from './AddMoneyDialog';
import { WhatsAppUsageSummary } from './WhatsAppUsageSummary';

const SECONDARY: Record<Exclude<BillingSection, 'overview'>, { title: string; hint: string }> = {
  transactions: { title: 'All wallet activity', hint: 'Every change to your wallet, newest first. Money held for an open order is not spent; it is released if the order is cancelled.' },
  whatsapp: { title: 'WhatsApp message usage', hint: 'How many WhatsApp messages your numbers sent, by type, and how many of the free ones are left.' },
  features: { title: 'Your features', hint: 'What is included in your plan, and any add-ons you have bought.' },
};
const isSection = (value: string | null): value is BillingSection =>
  value === 'overview' || value === 'transactions' || value === 'whatsapp' || value === 'features';

/**
 * Wallet & Billing (wallet-funded PAYG). ONE dashboard, no nested tabs: the wallet is the hero, beside the free-trial/account status;
 * below, your charges and your recent activity. Add Money is a guided dialog, never a form that pushes the page down. The full
 * activity history, WhatsApp usage and the feature list are separate pages reached by a link (?section=) with a way back. Everything is
 * read from Laravel, which enforces every decision; money is added to the wallet only after a SuperAdmin verifies a top-up.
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
  const { data: snapshot } = useBillingSnapshot(false);

  const [dialogOpen, setDialogOpen] = useState(false);
  // Where focus returns when the dialog closes: whatever opened it (the hero button, or the "Add money" action in an alert).
  const heroButton = useRef<HTMLButtonElement | null>(null);
  const opener = useRef<HTMLElement | null>(null);
  const openDialog = () => {
    opener.current = document.activeElement instanceof HTMLElement && document.activeElement !== document.body ? document.activeElement : heroButton.current;
    setDialogOpen(true);
  };
  const [refreshing, setRefreshing] = useState(false);

  const data = overview.data;
  const minimumMinor = data?.minimum_topup_minor ?? 0;
  // Only what the server says is available, and (once the receiving accounts are loaded) only methods that also have an account to
  // show. Nothing is offered on the strength of a fixed list.
  const methods = useMemo(() => {
    const offered = data?.payment_methods ?? [];
    return accounts.data ? offered.filter((m) => accounts.data!.some((a) => a.method === m)) : offered;
  }, [data, accounts.data]);
  const accountsLoaded = accounts.isSuccess;
  const noMethodsAvailable = Boolean(data) && (data!.payment_methods.length === 0 || (accountsLoaded && methods.length === 0));
  // A top-up can be submitted only when the payment details of at least one offered method are really loaded.
  const canTopUp = accountsLoaded && methods.length > 0;

  const refreshAll = async () => {
    await Promise.all([
      queryClient.invalidateQueries({ queryKey: overviewKey }),
      queryClient.invalidateQueries({ queryKey: topUpsKey }),
      queryClient.invalidateQueries({ queryKey: billingSummaryKey(workspaceId) }),
      queryClient.invalidateQueries({ queryKey: ['wallet-ledger', workspaceId] }),
    ]);
  };
  const handleRefresh = async () => {
    setRefreshing(true);
    try {
      await Promise.all([refreshAll(), refreshAccess().catch(() => undefined), queryClient.invalidateQueries({ queryKey: ['whatsapp-usage', workspaceId] })]);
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
      void Promise.all([refreshAll(), refreshAccess().catch(() => undefined)]);
    };
    document.addEventListener('visibilitychange', onReturn);
    return () => document.removeEventListener('visibilitychange', onReturn);
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [workspaceId, queryClient, refreshAccess]);

  // Another restaurant opening never keeps this one's dialog.
  useEffect(() => { setDialogOpen(false); }, [workspaceId]);

  if (overview.isLoading) {
    return <div className="py-12 flex justify-center text-ink-subtle"><Loader2 className="w-5 h-5 animate-spin" aria-label="Loading wallet" /></div>;
  }
  if (overview.isError || !data) {
    return (
      <Card className="p-6 space-y-3" role="alert">
        <p className="text-sm text-ink">Your wallet could not be loaded. Your session is still active.</p>
        <Button variant="outline" onClick={() => overview.refetch()}>Try again</Button>
      </Card>
    );
  }

  const openTopUp = () => {
    if (section !== 'overview') goTo('overview');
    openDialog();
  };

  // Secondary pages: one level only, with a link back. The main page below has no tabs.
  if (section !== 'overview') {
    const meta = SECONDARY[section];
    return (
      <div className="space-y-4" data-testid="wallet-billing" data-view={section}>
        <div className="space-y-2">
          <button
            type="button" onClick={() => goTo('overview')} data-testid="billing-back"
            className="inline-flex items-center gap-1.5 min-h-[44px] text-sm font-medium text-accent hover:underline focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-accent/30 rounded"
          >
            <ArrowLeft className="w-4 h-4" aria-hidden="true" /> Wallet &amp; Billing
          </button>
          <h2 className="text-xl font-bold tracking-tight text-ink">{meta.title}</h2>
          <p className="text-sm text-ink-muted max-w-2xl">{meta.hint}</p>
        </div>
        {section === 'transactions' && <BillingTransactions />}
        {section === 'whatsapp' && <BillingWhatsAppUsage />}
        {section === 'features' && <BillingPremiumFeatures />}
      </div>
    );
  }

  const wallet = data.wallet;
  const overdrawn = wallet.balance_minor < 0;
  const trialActive = snapshot?.trial.state === 'active';
  const ai = snapshot ? aiOrdersView(snapshot) : null;
  const caption = overdrawn
    ? 'Nothing is available to use.'
    : trialActive ? 'Saved for after your free trial.'
      : ai?.topUp ? 'Not enough to cover a new order commission.'
        : snapshot && chargesOtherChannels(snapshot) ? 'Available for order commissions.' : 'Available for WhatsApp AI order commissions.';

  return (
    <div className="space-y-5" data-testid="wallet-billing" data-view="overview">
      <AccountAlerts onAddFunds={openTopUp} canAddFunds={canSubmit && canTopUp} isOwner={canSubmit} />
      <BillingNotices />

      <div className="grid grid-cols-1 lg:grid-cols-12 gap-5">
        {/* Wallet: the hero */}
        <Card
          className={`lg:col-span-7 lg:row-start-1 border-0 text-white p-6 sm:p-8 flex flex-col justify-between gap-8 shadow-[0_8px_24px_-12px_rgba(21,128,61,0.55)] ${overdrawn ? 'bg-gradient-to-br from-rose-600 to-rose-800' : 'bg-gradient-to-br from-accent to-accent-strong'}`}
          data-testid="wallet-card" data-state={overdrawn ? 'negative' : 'ok'} aria-label="Wallet"
        >
          <div className="flex items-center justify-between gap-3">
            <h2 className="text-sm font-semibold text-white/90 flex items-center gap-2">
              <span className="rounded-xl bg-paper/15 p-2" aria-hidden="true"><Wallet className="w-4 h-4" /></span> Your wallet
            </h2>
            <Button
              variant="ghost" size="sm" onClick={handleRefresh} disabled={refreshing} aria-label="Refresh wallet"
              className="text-white/90 hover:bg-paper/15 hover:text-white min-h-[44px]"
            >
              <RefreshCw className={`w-3.5 h-3.5 mr-1.5 ${refreshing ? 'animate-spin' : ''}`} aria-hidden="true" /> Refresh
            </Button>
          </div>

          <div className="space-y-1">
            <p className="text-sm font-medium text-white/80">Available balance</p>
            <p className="text-4xl sm:text-5xl font-bold tracking-tight tabular-nums break-words" data-testid="wallet-available">{formatPkrMinor(wallet.available_minor)}</p>
            <p className="text-sm text-white/85" data-testid="wallet-balance-caption">{caption}</p>
            {data.pending_topups > 0 && (
              <button
                type="button" onClick={() => goTo('transactions')} data-testid="pending-claims-link"
                className="mt-2 inline-flex items-center gap-1.5 text-left text-xs font-semibold rounded-full bg-paper/20 hover:bg-paper/30 px-3 py-1.5 min-h-[44px] focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-white"
              >
                <Clock className="w-3.5 h-3.5 shrink-0" aria-hidden="true" />
                {data.pending_topups} top-up{data.pending_topups === 1 ? ' is' : 's are'} waiting for verification. Not part of your balance yet.
              </button>
            )}
            {wallet.reserved_minor > 0 && (
              <p className="text-sm text-white/85 pt-1" data-testid="wallet-held">
                <strong data-testid="wallet-reserved">{formatPkrMinor(wallet.reserved_minor)}</strong> is held for open orders. It is not spent: it is paid when the order is completed and released if it is cancelled.
              </p>
            )}
            {overdrawn && (
              <p className="text-sm text-white pt-1" data-testid="wallet-negative">
                Your balance is below zero after a reversed top-up. New verified top-ups first cover this amount; nothing is charged automatically.
              </p>
            )}
          </div>

          <div className="space-y-3">
            {canSubmit ? (
              <Button
                ref={heroButton} size="lg" onClick={openDialog} disabled={!canTopUp} data-testid="add-money" aria-haspopup="dialog"
                className="w-full sm:w-auto min-h-12 px-6 bg-paper text-accent-strong hover:bg-accent-soft font-semibold shadow-sm"
              >
                <Plus className="w-4 h-4 mr-1.5" aria-hidden="true" /> Add Money
              </Button>
            ) : (
              <p className="text-sm text-white/90" data-testid="owner-only-note">Only the restaurant owner can add money. You can view the wallet and its activity.</p>
            )}
            {noMethodsAvailable && (
              <p role="status" data-testid="no-payment-methods" className="text-sm rounded-xl bg-warning-soft text-warning p-3">
                No payment methods are currently available. Please contact OrderPilot support.
              </p>
            )}
            {accounts.isError && (
              <div role="alert" className="flex flex-wrap items-center gap-2 text-sm rounded-xl bg-danger-soft text-danger p-3">
                <span>The payment account details could not be loaded, so a top-up cannot be submitted right now.</span>
                <Button variant="outline" size="sm" onClick={() => accounts.refetch()}>Try again</Button>
              </div>
            )}
          </div>
        </Card>

        {/* Free trial / account status */}
        <div className="lg:col-span-5 lg:row-start-1"><TrialCard /></div>
        {/* Second row: each card keeps its own natural height (self-start), so opening "How charges work" never stretches Recent activity. */}
        {/* Charges */}
        <div className="lg:col-span-5 lg:col-start-8 lg:row-start-2 lg:self-start"><ChargesSection onAddFunds={canSubmit && canTopUp ? openTopUp : undefined} /></div>
        {/* Recent activity, then WhatsApp message usage in the same column (it used to sit below everything, under the long charges card) */}
        <div className="lg:col-span-7 lg:col-start-1 lg:row-start-2 lg:self-start space-y-5">
          <RecentActivity onViewAll={() => goTo('transactions')} />
          <WhatsAppUsageSummary onOpen={() => goTo('whatsapp')} />
        </div>
      </div>

      <p className="text-sm text-ink-muted flex flex-wrap items-center gap-x-4 gap-y-1" data-testid="billing-more">
        <span>More:</span>
        <button type="button" className="font-medium text-accent hover:underline min-h-[44px]" onClick={() => goTo('features')}>Your features</button>
      </p>

      {canSubmit && (
        <AddMoneyDialog
          open={dialogOpen} onOpenChange={setDialogOpen} minimumMinor={minimumMinor} methods={methods} accounts={accounts.data ?? []}
          canTopUp={canTopUp} onSubmitted={refreshAll} onViewStatus={() => goTo('transactions')} returnFocusTo={opener}
        />
      )}
    </div>
  );
}
