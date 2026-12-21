import { useEffect, useRef, useState, type ReactNode } from 'react';
import { useSearchParams } from 'react-router-dom';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import { CheckCircle2, ChevronDown, Clock, Download, Lock, Loader2, Sparkles } from 'lucide-react';
import { useWorkspaceStore } from '../../../store/workspace.store';
import { useFeatureAvailable } from '../../../hooks/useFeatureLock';
import { PREMIUM_FEATURE_LABELS, premiumLockFor, type PremiumFeature } from '../../../lib/premiumAccess';
import { Button } from '../../../components/ui/button';
import { Card } from '../../../components/ui/card';
import { formatInZone } from '../../../lib/billingDisplay';
import { formatPkrMinor, walletBillingApi } from '../../settings/api/walletBillingApi';
import { useRestoreFocus } from '../../superadmin/finance/plans/useRestoreFocus';
import { PayInvoiceDialog } from './PayInvoiceDialog';
import { ManageSubscriptionCard } from './ManageSubscriptionCard';
import { ChangePlanDialog } from '../../../components/shared/ChangePlanDialog';
import { NoticeLanguageSetting } from './NoticeLanguageSetting';
import { INVOICE_STATUS, KIND_LABELS, PAYMENT_VIEW, STATE_VIEW, StatusBadge, dayInZone } from './billingViews';
import { InvoiceDetailDialog } from './InvoiceDetailDialog';
import { ModelTransitionCard } from './ModelTransitionCard';
import {
  saveBlob, subscriptionBillingApi,
  type AiUsage, type OwnerSubscription, type PlanSnapshot, type SubscriptionInvoice, type SubscriptionPayment,
} from './subscriptionBillingApi';

function priceText(plan: PlanSnapshot): string {
  return `${formatPkrMinor(plan.price_minor)}${plan.interval === 'month' ? ' per month' : ''}`;
}

function planText(plan: PlanSnapshot): string {
  return `${plan.name}, version ${plan.version}`;
}

/** The headline and the plain-words consequence of each state. Dates are in the restaurant's time zone. */
function stateCopy(sub: OwnerSubscription, tz: string): { headline: string; detail: string } {
  const covered = formatInZone(sub.covered_until, tz);
  const graceEnd = formatInZone(sub.grace_ends_at, tz);
  switch (sub.state) {
    case 'trialing':
      return {
        headline: covered ? `Your free trial runs until ${covered}.` : 'You are on a free trial.',
        detail: 'Pay your invoice before the trial ends so your plan continues without a break.',
      };
    case 'active':
    {
      const paid = sub.paid_until === undefined ? covered : formatInZone(sub.paid_until, tz);
      return { headline: paid ? `Your plan is paid until ${paid}.` : covered ? `Your plan is active until ${covered}.` : 'Your plan is active.', detail: 'Everything in your plan is available.' };
    }
    case 'grace':
      return {
        headline: graceEnd ? `Your payment is overdue. Please pay by ${graceEnd}.` : 'Your payment is overdue. Please pay as soon as you can.',
        detail: 'Your plan still works for now. If the invoice is not paid in time, new orders and the AI assistant stop.',
      };
    case 'expired':
      return {
        headline: covered ? `Your plan ended on ${covered}.` : 'Your plan has ended.',
        detail: 'New orders and the AI assistant are stopped. You can still sign in, pay your invoice, download documents, and finish existing orders and chats. Both start again after your payment is verified.',
      };
    case 'cancelled':
    default:
      return {
        headline: covered ? `Your subscription was cancelled and ended on ${covered}.` : 'Your subscription was cancelled.',
        detail: 'New orders and the AI assistant are stopped. You can still sign in, download documents, and finish existing orders and chats. To start again, pay the open invoice if there is one, or contact OrderPilot support.',
      };
  }
}

const DAY_MS = 86_400_000;

/** Days left and "day X of N" of a free trial, from the server's two dates (display only; nothing is decided from it). */
function trialProgress(sub: OwnerSubscription): { left: number; day: number; total: number; percent: number } | null {
  if (sub.state !== 'trialing' || !sub.trial_ends_at) return null;
  const end = Date.parse(sub.trial_ends_at);
  const start = sub.started_at ? Date.parse(sub.started_at) : NaN;
  if (!Number.isFinite(end) || !Number.isFinite(start) || end <= start) return null;
  const total = Math.max(1, Math.round((end - start) / DAY_MS));
  const left = Math.max(0, Math.ceil((end - Date.now()) / DAY_MS));
  const day = Math.min(total, Math.max(1, total - left + 1));
  return { left, day, total, percent: Math.min(100, Math.max(2, Math.round(((total - left) / total) * 100))) };
}

/** The date row of the summary: the one date that matters in each state (QA-BILL-14: never two deadlines while overdue). */
function keyDate(sub: OwnerSubscription): { label: string; iso: string; testId: string } | null {
  if (sub.state === 'grace') return sub.grace_ends_at ? { label: 'Pay by', iso: sub.grace_ends_at, testId: 'grace-ends' } : null;
  if (!sub.covered_until) return null;
  if (sub.state === 'trialing') return { label: 'Trial ends', iso: sub.covered_until, testId: 'covered-until' };
  if (sub.state === 'expired' || sub.state === 'cancelled') return { label: 'Ended', iso: sub.covered_until, testId: 'covered-until' };
  // "Paid until" only for a period that was paid (QA-BILL-13). An older server without paid_until keeps the covered date.
  if (sub.paid_until === undefined || sub.paid_until) return { label: 'Paid until', iso: sub.paid_until ?? sub.covered_until, testId: 'covered-until' };
  return { label: 'Active until', iso: sub.covered_until, testId: 'covered-until' };
}

/**
 * The subscription at a glance, in one compact card: plan and price, the state, the one date that matters, the invoice to pay (if
 * any) and the actions. Everything else (features, AI use, cancel, switch model, e-mail language) sits under "Plan details".
 */
export function SubscriptionStatusCard({ sub, timezone, invoice, actions }: { sub: OwnerSubscription; timezone: string; invoice?: ReactNode; actions?: ReactNode }) {
  const view = STATE_VIEW[sub.state] ?? STATE_VIEW.expired;
  const copy = stateCopy(sub, timezone);
  const trial = trialProgress(sub);
  const date = keyDate(sub);
  return (
    <Card className="p-4 sm:p-5 rounded-xl space-y-4" data-testid="subscription-status-card" aria-labelledby="subscription-status-heading">
      <div className="flex flex-wrap items-start justify-between gap-x-4 gap-y-2">
        <div className="min-w-0">
          <h2 id="subscription-status-heading" className="sr-only">Your subscription</h2>
          {sub.plan && (
            <>
              <p className="text-lg font-semibold text-ink" data-testid="plan-name">{sub.plan.name}<span className="text-sm font-normal text-ink-muted">, version {sub.plan.version}</span></p>
              <p className="text-sm text-ink-muted" data-testid="plan-price"><span className="tabular-nums text-ink">{formatPkrMinor(sub.plan.price_minor)}</span>{sub.plan.interval === 'month' ? ' per month' : ''}</p>
            </>
          )}
        </div>
        <StatusBadge view={view} testId="subscription-state" />
      </div>

      {trial && (
        <div className="space-y-1.5" data-testid="trial-progress">
          <div className="flex justify-between text-xs text-ink-muted"><span className="font-medium text-ink">{trial.left} {trial.left === 1 ? 'day' : 'days'} of free trial left</span><span>Day {trial.day} of {trial.total}</span></div>
          <div className="h-1.5 w-full rounded-full bg-counter overflow-hidden" role="progressbar" aria-label="Free trial progress" aria-valuemin={0} aria-valuemax={100} aria-valuenow={trial.percent}>
            <div className="h-full rounded-full bg-accent" style={{ width: `${trial.percent}%` }} />
          </div>
        </div>
      )}

      <div role="status" aria-live="polite" className="space-y-0.5" data-testid="subscription-state-copy">
        <p className="text-sm font-medium text-ink">{copy.headline}</p>
        <p className="text-sm text-ink-muted">{copy.detail}</p>
      </div>

      {(date || sub.cancel_at_period_end || sub.scheduled_change) && (
        <div className="space-y-1 text-sm">
          {date && (
            <p className="text-ink"><span className="text-ink-muted">{date.label}: </span><span className="font-medium" data-testid={date.testId}>{formatInZone(date.iso, timezone)}</span></p>
          )}
          {sub.cancel_at_period_end && sub.state !== 'cancelled' && (
            <p className="text-ink" data-testid="cancel-notice">
              Your subscription will end{sub.covered_until ? ` on ${formatInZone(sub.covered_until, timezone)}` : ' at the end of the paid period'} and will not renew.
            </p>
          )}
          {sub.scheduled_change && (
            <p className="text-ink" data-testid="scheduled-change-notice">
              {sub.scheduled_change.effective_period_start ? `From ${formatInZone(sub.scheduled_change.effective_period_start, timezone)}` : 'From your next period'}, your plan changes to {planText(sub.scheduled_change.plan)} at {priceText(sub.scheduled_change.plan)}.
            </p>
          )}
        </div>
      )}

      {(invoice || actions) && (
        <div className="space-y-3 border-t border-line pt-4" data-testid="open-invoice-card" aria-labelledby="open-invoice-heading">
          {invoice}
          {actions && <div className="flex flex-wrap gap-2" data-testid="subscription-actions">{actions}</div>}
        </div>
      )}
    </Card>
  );
}

/** Shown only when the plan really has a daily AI limit. A restaurant without one sees nothing about AI limits. */
export function AiUsageCard({ usage, timezone }: { usage: AiUsage | null; timezone: string }) {
  if (!usage || !usage.applies || usage.limit === null || usage.limit <= 0) return null;
  const used = Math.max(0, usage.used_today ?? 0);
  const percent = Math.min(100, Math.round((used / usage.limit) * 100));
  const reached = used >= usage.limit;
  return (
    <Card className="p-4 sm:p-5 rounded-xl space-y-3" data-testid="ai-usage-card" aria-labelledby="ai-usage-heading">
      <h2 id="ai-usage-heading" className="text-base font-semibold text-ink">AI assistant use today</h2>
      <p className="text-sm text-ink" data-testid="ai-usage-text">
        <span className="font-semibold tabular-nums">{used}</span> of <span className="font-semibold tabular-nums">{usage.limit}</span> AI replies used today
      </p>
      <div
        role="progressbar" aria-label="AI replies used today" aria-valuemin={0} aria-valuemax={usage.limit} aria-valuenow={Math.min(used, usage.limit)}
        aria-valuetext={`${used} of ${usage.limit} used`} className="h-2 w-full rounded-full bg-line overflow-hidden"
      >
        <div className={`h-full ${reached ? 'bg-danger' : 'bg-accent'}`} style={{ width: `${percent}%` }} />
      </div>
      <p className="text-xs text-ink-muted" role="status" aria-live="polite">
        {reached ? 'You have reached today’s limit. ' : ''}
        {usage.resets_at ? `The count starts again at ${formatInZone(usage.resets_at, usage.timezone || timezone)}.` : ''}
      </p>
    </Card>
  );
}

const PLAN_MODULES: PremiumFeature[] = ['public_storefront', 'web_ordering', 'website_customization', 'table_ordering', 'meta_cloud_api', 'whatsapp_gateway', 'ai_bot', 'order_placement', 'analytics', 'knowledge_faqs', 'menu_flyer_processing', 'menu_image_import'];

/** What the plan includes, read from the same entitlements that lock and unlock every screen (so this list can never disagree with them). */
export function PlanFeaturesCard({ stopped = false }: { stopped?: boolean }) {
  const features = useWorkspaceStore((st) => st.currentWorkspace.features);
  const entitlements = useWorkspaceStore((st) => st.currentWorkspace.entitlements);
  const isSuperAdmin = useWorkspaceStore((st) => Boolean(st.currentUser?.is_superadmin));
  const rows = PLAN_MODULES.filter((f) => entitlements?.[f] !== undefined || features?.[f] !== undefined)
    .map((f) => ({ f, included: premiumLockFor(f, features, isSuperAdmin, entitlements) === null }));
  if (rows.length === 0) return null;
  if (stopped) {
    // While the plan is stopped every feature is locked, so the lock list would wrongly say paid features are "not in your plan" (QA-BILL-14).
    return (
      <Card className="p-4 sm:p-5 rounded-xl space-y-1" data-testid="plan-features-card" aria-labelledby="plan-features-heading">
        <h2 id="plan-features-heading" className="text-base font-semibold text-ink">What is in your plan</h2>
        <p className="text-sm text-ink-muted" data-testid="plan-features-stopped">The features of your plan are stopped while the plan is not active. They come back as soon as a payment is verified.</p>
      </Card>
    );
  }
  return (
    <Card className="p-4 sm:p-5 rounded-xl space-y-3" data-testid="plan-features-card" aria-labelledby="plan-features-heading">
      <h2 id="plan-features-heading" className="text-base font-semibold text-ink">What is in your plan</h2>
      <ul className="grid gap-x-6 gap-y-2 sm:grid-cols-2 lg:grid-cols-3 text-sm">
        {rows.map(({ f, included }) => (
          <li key={f} className="flex items-center gap-2" data-testid={`plan-feature-${f}`} data-included={included}>
            {included
              ? <CheckCircle2 className="w-4 h-4 shrink-0 text-accent" aria-hidden="true" />
              : <Lock className="w-4 h-4 shrink-0 text-ink-subtle" aria-hidden="true" />}
            <span className={included ? 'text-ink' : 'text-ink-muted'}>{PREMIUM_FEATURE_LABELS[f]}{included ? '' : ' (not in your plan)'}</span>
          </li>
        ))}
      </ul>
    </Card>
  );
}

function useDownload() {
  const [busy, setBusy] = useState<string | null>(null);
  const [error, setError] = useState<string | null>(null);
  const run = async (key: string, load: () => Promise<Blob>, filename: string) => {
    setBusy(key);
    setError(null);
    try {
      saveBlob(await load(), filename);
    } catch {
      setError('The document could not be downloaded. Please try again.');
    } finally {
      setBusy(null);
    }
  };
  return { busy, error, run };
}

/**
 * Wallet & Billing for a restaurant on a monthly subscription. Everything shown is read from Laravel (state, dates, amounts, which
 * documents exist); coverage changes only when OrderPilot verifies a payment. The owner can pay and download; a manager can read
 * and download. Billing stays fully usable in every state, including expired and cancelled.
 */
export function MonthlyBilling() {
  const queryClient = useQueryClient();
  const workspaceId = useWorkspaceStore((s) => s.currentWorkspace.id);
  const timezone = useWorkspaceStore((s) => s.currentWorkspace.timezone) || 'Asia/Karachi';
  const role = String(useWorkspaceStore((s) => s.currentUser?.role) || '').toLowerCase();
  const isOwner = role === 'owner';
  const enabled = Boolean(workspaceId);

  const overview = useQuery({ queryKey: ['subscription-overview', workspaceId], queryFn: subscriptionBillingApi.getOverview, enabled });
  const invoices = useQuery({ queryKey: ['subscription-invoices', workspaceId], queryFn: subscriptionBillingApi.getInvoices, enabled });
  const payments = useQuery({ queryKey: ['subscription-payments', workspaceId], queryFn: subscriptionBillingApi.getPayments, enabled });
  const accounts = useQuery({ queryKey: ['wallet-receiving-accounts', workspaceId], queryFn: walletBillingApi.getReceivingAccounts, enabled: enabled && isOwner, staleTime: 60_000 });
  // A balance kept from pay-as-you-go stays the restaurant's money after a switch, so it is shown (QA-BILL-4). Nothing shows when the wallet cannot be read.
  const wallet = useQuery({ queryKey: ['wallet-overview', workspaceId], queryFn: walletBillingApi.getOverview, enabled, staleTime: 60_000, retry: false });

  const [payOpen, setPayOpen] = useState(false);
  const [changeOpen, setChangeOpen] = useState(false);
  const [detail, setDetail] = useState<{ id: string; view: 'invoice' | 'receipt' } | null>(null);
  const restaurantName = useWorkspaceStore((s) => s.currentWorkspace.name) || 'Your restaurant';
  const aiInPlan = useFeatureAvailable('ai_bot');   // a plan without the AI assistant has no AI usage to show
  const [searchParams, setSearchParams] = useSearchParams();
  useEffect(() => {
    if (searchParams.get('changePlan') === '1') { setChangeOpen(true); searchParams.delete('changePlan'); setSearchParams(searchParams, { replace: true }); }
  }, [searchParams, setSearchParams]);
  const { remember, onCloseAutoFocus } = useRestoreFocus('[data-testid="pay-invoice"]');
  const download = useDownload();
  const paymentsById = new Map<string, SubscriptionPayment>((payments.data ?? []).map((p) => [p.id, p]));

  const refreshAll = async () => {
    await Promise.all(['subscription-overview', 'subscription-invoices', 'subscription-payments'].map((k) => queryClient.invalidateQueries({ queryKey: [k, workspaceId] })));
  };

  if (overview.isLoading) {
    return <Card className="p-6 rounded-xl flex items-center gap-2 text-sm text-ink-muted" role="status" data-testid="monthly-loading"><Loader2 className="w-4 h-4 animate-spin" aria-hidden="true" /> Loading your subscription...</Card>;
  }
  if (overview.isError || !overview.data) {
    return (
      <Card className="p-6 rounded-xl space-y-3" role="alert" data-testid="monthly-error">
        <p className="text-sm text-ink">Your subscription could not be loaded just now.</p>
        <Button variant="outline" onClick={() => void overview.refetch()}>Try again</Button>
      </Card>
    );
  }

  const sub = overview.data.subscription;
  const servicingOff = overview.data.servicing?.enabled === false;
  const openInvoice = (invoices.data ?? []).find((i) => i.status === 'open') ?? null;
  const pendingPayment = openInvoice?.payment?.status === 'pending_verification' ? openInvoice.payment : null;
  const history = invoices.data ?? [];
  const keptBalance = wallet.data?.wallet?.available_minor ?? 0;
  const payments_ = payments.data ?? [];

  const invoiceBlock = (
    <div className="space-y-3">
      <h3 id="open-invoice-heading" className="sr-only">Current invoice</h3>
      {invoices.isLoading && <p className="text-sm text-ink-muted" role="status">Loading...</p>}
      {invoices.isError && <p className="text-sm text-danger" role="alert">Your invoices could not be loaded. Reload the page to try again.</p>}
      {!invoices.isLoading && !invoices.isError && !openInvoice && <p className="text-sm text-ink-muted" data-testid="no-open-invoice">You have no invoice to pay right now.</p>}
      {openInvoice && (
        <>
          <dl className="flex flex-wrap gap-x-6 gap-y-2 text-sm">
            <div><dt className="text-xs text-ink-muted">Invoice</dt><dd className="font-medium text-ink" data-testid="open-invoice-number">{openInvoice.invoice_number}</dd></div>
            <div><dt className="text-xs text-ink-muted">Amount due</dt><dd className="font-medium text-ink tabular-nums" data-testid="open-invoice-amount">{formatPkrMinor(openInvoice.amount_minor)}</dd></div>
            <div><dt className="text-xs text-ink-muted">Plan</dt><dd className="font-medium text-ink">{openInvoice.plan_name}{openInvoice.plan_version ? `, version ${openInvoice.plan_version}` : ''}</dd></div>
            <div><dt className="text-xs text-ink-muted">Due</dt><dd className="font-medium text-ink">{formatInZone(openInvoice.due_at, timezone)}</dd></div>
          </dl>
          {openInvoice.terms_changed && (
            <p className="text-sm rounded-lg border border-warning/30 bg-warning-soft px-3 py-2 text-ink" data-testid="open-invoice-terms-changed">
              The plan terms on this invoice are different from your previous invoice. You will be asked to confirm them when you pay.
            </p>
          )}
          {pendingPayment ? (
            <p role="status" aria-live="polite" className="text-sm rounded-lg border border-warning/30 bg-warning-soft px-3 py-2 text-ink" data-testid="payment-pending-notice">
              <Clock className="w-4 h-4 inline mr-1.5 -mt-0.5" aria-hidden="true" />
              Your payment was submitted and is waiting to be verified. Your plan period starts after it is verified.
            </p>
          ) : (
            !isOwner && <p className="text-sm text-ink-muted" data-testid="manager-readonly">Only the restaurant owner can pay this invoice.</p>
          )}
          {servicingOff && !pendingPayment && (
            <p role="status" className="text-sm rounded-lg border border-warning/30 bg-warning-soft px-3 py-2 text-ink" data-testid="servicing-off-notice">
              Submitting a payment is temporarily unavailable. You can still read and download your invoices. Please try again later or contact OrderPilot support.
            </p>
          )}
        </>
      )}
    </div>
  );

  return (
    <div className="space-y-4" data-testid="monthly-billing">
      {!sub ? (
        <Card className="p-6 rounded-xl space-y-1" role="status" data-testid="no-subscription">
          <p className="text-sm font-medium text-ink">No subscription is set up for this restaurant yet.</p>
          <p className="text-sm text-ink-muted">Please contact OrderPilot support.</p>
        </Card>
      ) : (
        <SubscriptionStatusCard
          sub={sub} timezone={timezone} invoice={invoiceBlock}
          actions={(
            <>
              {isOwner && openInvoice && !pendingPayment && (
                <Button type="button" className="min-h-11" disabled={servicingOff} title={servicingOff ? 'Submitting a payment is temporarily unavailable.' : undefined} onClick={() => { remember(); setPayOpen(true); }} data-testid="pay-invoice">Pay {formatPkrMinor(openInvoice.amount_minor)}</Button>
              )}
              {openInvoice && (
                <Button
                  type="button" variant="outline" className="min-h-11" data-testid="download-open-invoice"
                  disabled={download.busy === openInvoice.id}
                  onClick={() => void download.run(openInvoice.id, () => subscriptionBillingApi.downloadInvoicePdf(openInvoice.id), `invoice-${openInvoice.invoice_number}.pdf`)}
                >
                  {download.busy === openInvoice.id ? <Loader2 className="w-4 h-4 mr-1.5 animate-spin" aria-hidden="true" /> : <Download className="w-4 h-4 mr-1.5" aria-hidden="true" />}
                  Invoice PDF
                </Button>
              )}
              {isOwner && <Button type="button" variant="ghost" className="min-h-11" onClick={() => setChangeOpen(true)} data-testid="change-plan-billing"><Sparkles className="w-4 h-4 mr-1.5" aria-hidden="true" />Change plan</Button>}
            </>
          )}
        />
      )}

      {keptBalance > 0 && (
        <p className="text-sm text-ink px-1" data-testid="kept-wallet-balance">
          Your wallet still holds <span className="font-medium tabular-nums">{formatPkrMinor(keptBalance)}</span> from pay-as-you-go. It stays yours; contact OrderPilot support to use or withdraw it.
        </p>
      )}

      {download.error && <p role="alert" className="text-sm text-danger" data-testid="download-error">{download.error}</p>}

      {!invoices.isLoading && !invoices.isError && history.length === 0 && !payments.isLoading && !payments.isError && payments_.length === 0 ? (
        <Card className="p-4 sm:p-5 rounded-xl space-y-1" data-testid="billing-empty-history">
          <h2 className="text-base font-semibold text-ink">Billing history</h2>
          <p className="text-sm text-ink-muted">Nothing yet. Your first invoice appears here before your trial ends, and every payment you make is listed with its receipt.</p>
        </Card>
      ) : (
        <Card className="rounded-xl overflow-hidden" aria-labelledby="billing-history-heading">
          <div className="px-4 sm:px-5 pt-4 pb-2"><h2 id="billing-history-heading" className="text-base font-semibold text-ink">Billing history</h2></div>
          <div data-testid="invoice-history">
            <h3 className="px-4 sm:px-5 pb-1 text-xs font-medium text-ink-muted">Invoices</h3>
            {history.length === 0 ? (
              <p className="px-4 sm:px-5 pb-4 text-sm text-ink-muted">No invoices yet.</p>
            ) : (
              <div className="overflow-x-auto">
                <table className="w-full text-sm">
                  <caption className="sr-only">Your subscription invoices, newest first</caption>
                  <thead>
                    <tr className="text-left text-xs text-ink-muted border-y border-line">
                      <th scope="col" className="px-4 sm:px-5 py-2 font-medium">Invoice</th>
                      <th scope="col" className="hidden sm:table-cell px-3 py-2 font-medium">Issued</th>
                      <th scope="col" className="px-3 py-2 font-medium">Amount</th>
                      <th scope="col" className="px-3 py-2 font-medium">Status</th>
                      <th scope="col" className="hidden md:table-cell px-3 py-2 font-medium">Period</th>
                      <th scope="col" className="px-4 sm:px-5 py-2 font-medium text-right"><span className="sr-only">Documents</span></th>
                    </tr>
                  </thead>
                  <tbody className="divide-y divide-line">
                    {history.map((inv) => {
                      const paymentRow = inv.payment ? paymentsById.get(inv.payment.id) : undefined;
                      const period = paymentRow?.activated_period;
                      return (
                        <tr key={inv.id} data-testid={`invoice-row-${inv.invoice_number}`} className="cursor-pointer hover:bg-counter/60" onClick={(e) => { if (!(e.target as HTMLElement).closest('button')) setDetail({ id: inv.id, view: 'invoice' }); }}>
                          <th scope="row" className="px-4 sm:px-5 py-2.5 text-left font-medium text-ink">
                            <button
                              type="button" className="-mx-1 min-h-11 rounded px-1 text-left font-medium underline-offset-2 hover:underline focus:outline-none focus-visible:ring-2 focus-visible:ring-accent sm:min-h-0"
                              aria-label={`View invoice ${inv.invoice_number}`} data-testid={`view-invoice-${inv.invoice_number}`} onClick={() => setDetail({ id: inv.id, view: 'invoice' })}
                            >{inv.invoice_number}</button>
                            <span className="block text-xs font-normal text-ink-muted">{KIND_LABELS[inv.kind] ?? inv.kind}<span className="sm:hidden"> · {dayInZone(inv.issued_at, timezone)}</span></span>
                          </th>
                          <td className="hidden sm:table-cell px-3 py-2.5 text-ink-muted">{dayInZone(inv.issued_at, timezone)}</td>
                          <td className="px-3 py-2.5 tabular-nums text-ink">{formatPkrMinor(inv.amount_minor)}</td>
                          <td className="px-3 py-2.5"><StatusBadge view={INVOICE_STATUS[inv.status]} /></td>
                          <td className="hidden md:table-cell px-3 py-2.5 text-ink-muted" data-testid="invoice-period">
                            {period ? `${dayInZone(period.starts_at, timezone)} to ${dayInZone(period.ends_at, timezone)}` : inv.status === 'void' && inv.void_reason ? 'Void' : ''}
                          </td>
                          <td className="px-4 sm:px-5 py-2.5 text-right whitespace-nowrap">
                            <Button
                              type="button" variant="ghost" size="sm" aria-label={`Download invoice ${inv.invoice_number} as PDF`} data-testid={`download-invoice-${inv.invoice_number}`}
                              disabled={download.busy === inv.id}
                              onClick={() => void download.run(inv.id, () => subscriptionBillingApi.downloadInvoicePdf(inv.id), `invoice-${inv.invoice_number}.pdf`)}
                            >
                              <Download className="w-4 h-4 sm:mr-1" aria-hidden="true" /><span className="hidden sm:inline">Invoice</span>
                            </Button>
                            {inv.has_receipt && inv.payment && (
                              <Button
                                type="button" variant="ghost" size="sm" aria-label={`Download payment receipt for invoice ${inv.invoice_number}`} data-testid={`download-receipt-${inv.invoice_number}`}
                                disabled={download.busy === inv.payment.id}
                                onClick={() => void download.run(inv.payment!.id, () => subscriptionBillingApi.downloadReceipt(inv.payment!.id), `receipt-${inv.invoice_number}.pdf`)}
                              >
                                <Download className="w-4 h-4 sm:mr-1" aria-hidden="true" /><span className="hidden sm:inline">Payment receipt</span>
                              </Button>
                            )}
                          </td>
                        </tr>
                      );
                    })}
                  </tbody>
                </table>
              </div>
            )}
          </div>

          <div data-testid="payment-history" className="pt-3">
            <h3 className="px-4 sm:px-5 pb-1 text-xs font-medium text-ink-muted">Payments</h3>
            {payments.isError ? (
              <p className="px-4 sm:px-5 pb-4 text-sm text-danger" role="alert">Your payments could not be loaded. Reload the page to try again.</p>
            ) : payments_.length === 0 ? (
              <p className="px-4 sm:px-5 pb-4 text-sm text-ink-muted">No payments yet.</p>
            ) : (
              <div className="overflow-x-auto">
                <table className="w-full text-sm">
                  <caption className="sr-only">Your subscription payments, newest first</caption>
                  <thead>
                    <tr className="text-left text-xs text-ink-muted border-y border-line">
                      <th scope="col" className="px-4 sm:px-5 py-2 font-medium">Invoice</th>
                      <th scope="col" className="px-3 py-2 font-medium">Submitted</th>
                      <th scope="col" className="px-3 py-2 font-medium">Amount</th>
                      <th scope="col" className="hidden md:table-cell px-3 py-2 font-medium">Reference</th>
                      <th scope="col" className="px-4 sm:px-5 py-2 font-medium">Status</th>
                    </tr>
                  </thead>
                  <tbody className="divide-y divide-line">
                    {payments_.map((p) => (
                      <tr key={p.id} data-testid={`payment-row-${p.id}`}>
                        <th scope="row" className="px-4 sm:px-5 py-2.5 text-left font-medium text-ink">{p.invoice_number ?? ''}</th>
                        <td className="px-3 py-2.5 text-ink-muted">{formatInZone(p.submitted_at, timezone)}</td>
                        <td className="px-3 py-2.5 tabular-nums text-ink">{formatPkrMinor(p.amount_minor)}</td>
                        <td className="hidden md:table-cell px-3 py-2.5 text-ink-muted break-all">{p.external_reference ?? ''}</td>
                        <td className="px-4 sm:px-5 py-2.5">
                          <StatusBadge view={PAYMENT_VIEW[p.status] ?? PAYMENT_VIEW.pending_verification} testId={`payment-status-${p.status}`} />
                          {p.status === 'rejected' && p.reject_reason && <span className="block text-xs text-ink-muted mt-1">Reason: {p.reject_reason}</span>}
                          {p.status === 'reversed' && <span className="block text-xs text-ink-muted mt-1">This payment was reversed and no longer counts.</span>}
                        </td>
                      </tr>
                    ))}
                  </tbody>
                </table>
              </div>
            )}
          </div>
        </Card>
      )}

      <details className="group rounded-xl border border-line bg-paper" data-testid="plan-details">
        <summary className="flex min-h-11 cursor-pointer list-none items-center justify-between gap-3 rounded-xl px-4 sm:px-5 py-3 focus:outline-none focus-visible:ring-2 focus-visible:ring-accent [&::-webkit-details-marker]:hidden">
          <span>
            <span className="block text-sm font-semibold text-ink">Plan details and settings</span>
            <span className="block text-xs text-ink-muted">Features, AI use, cancel or switch billing, e-mail language</span>
          </span>
          <ChevronDown className="h-4 w-4 shrink-0 text-ink-muted transition-transform group-open:rotate-180" aria-hidden="true" />
        </summary>
        <div className="space-y-4 border-t border-line p-3 sm:p-4">
          {aiInPlan && <AiUsageCard usage={overview.data.ai_usage} timezone={timezone} />}
          <PlanFeaturesCard stopped={sub?.state === 'expired' || sub?.state === 'cancelled'} />
          {isOwner && sub && <ManageSubscriptionCard sub={sub} workspaceId={workspaceId} timezone={timezone} servicingOff={servicingOff} />}
          {isOwner && sub && <ModelTransitionCard workspaceId={workspaceId} timezone={timezone} />}
          <NoticeLanguageSetting workspaceId={workspaceId} isOwner={isOwner} />
        </div>
      </details>

      <ChangePlanDialog open={changeOpen} onOpenChange={setChangeOpen} />
      <InvoiceDetailDialog
        invoice={detail ? history.find((i) => i.id === detail.id) ?? null : null}
        payment={(() => { const inv = detail ? history.find((i) => i.id === detail.id) : undefined; return inv?.payment ? paymentsById.get(inv.payment.id) : undefined; })()}
        restaurantName={restaurantName} timezone={timezone} view={detail?.view ?? 'invoice'}
        onViewChange={(view) => setDetail((d) => (d ? { ...d, view } : d))} onClose={() => setDetail(null)}
      />

      {isOwner && openInvoice && (
        <PayInvoiceDialog
          open={payOpen} onOpenChange={setPayOpen} invoice={openInvoice} accounts={accounts.data ?? []} accountsLoading={accounts.isLoading}
          onSubmitted={refreshAll} onCloseAutoFocus={onCloseAutoFocus}
        />
      )}
    </div>
  );
}
