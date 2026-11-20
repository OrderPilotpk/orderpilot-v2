import { useEffect, useMemo, useState, type ReactNode } from 'react';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import { Link, useLocation, useNavigate, useSearchParams } from 'react-router-dom';
import { AlertCircle, ArrowLeft, RefreshCw } from 'lucide-react';
import { Badge } from '../../../../components/ui/badge';
import { Button } from '../../../../components/ui/button';
import { Skeleton } from '../../../../components/ui/skeleton';
import { commercialBillingAdminApi, formatAccountLimitMoney, type PricingVersion } from '../../api/commercialBillingAdminApi';
import { CommercialOrderDrawer } from '../../components/CommercialOrderDrawer';
import { getFinancePeriodRange } from '../financePeriod';
import type { ProfileAnchor } from '../financeRoutes';
import {
  AccessSection, CommissionTermsCard, ContributionSection, FeaturesSection, HistorySection, WalletPositionSection, WhatsAppSection,
} from '../payg/PrepaidRestaurantPanel';
import { Empty } from '../payg/paygUi';
import {
  DetailOrdersTab, DetailOverviewTab, DetailPaymentsTab, DetailSettingsTab, DetailWeeklyBillsTab, FreeTrialNotice,
} from '../RestaurantBillingSections';
import { BillingModeBadge, RestaurantWalletTab } from '../RestaurantWalletTab';
import { WeeklyBillDetailDialog } from '../WeeklyBillDetailDialog';

const ANCHORS: Array<{ id: ProfileAnchor; label: string }> = [
  { id: 'position', label: 'Financial position' },
  { id: 'pricing', label: 'Pricing' },
  { id: 'activity', label: 'Activity' },
  { id: 'whatsapp', label: 'WhatsApp' },
  { id: 'controls', label: 'Account controls' },
  { id: 'history', label: 'Audit history' },
];

function ProfileSection({ id, title, purpose, children }: { id: ProfileAnchor; title: string; purpose: string; children: ReactNode }) {
  return (
    <section id={id} aria-labelledby={`profile-${id}`} className="scroll-mt-24 space-y-3" data-testid={`profile-${id}`}>
      <div>
        <h3 id={`profile-${id}`} className="text-lg font-bold text-slate-900">{title}</h3>
        <p className="text-sm text-slate-500">{purpose}</p>
      </div>
      {children}
    </section>
  );
}

/** A group of rows that loads only when opened, so a long profile does not fetch every list at once. */
function Disclosure({ title, hint, defaultOpen = false, testId, children }: { title: string; hint?: string; defaultOpen?: boolean; testId: string; children: ReactNode }) {
  const [open, setOpen] = useState(defaultOpen);
  return (
    <div className="rounded-xl border border-slate-200 bg-white" data-testid={testId}>
      <button type="button" aria-expanded={open} onClick={() => setOpen(!open)} className="flex w-full items-center justify-between gap-3 px-4 py-3 text-left">
        <span><span className="text-sm font-semibold text-slate-900">{title}</span>{hint && <span className="ml-2 text-xs text-slate-500">{hint}</span>}</span>
        <span className="text-xs font-medium text-emerald-700">{open ? 'Hide' : 'Show'}</span>
      </button>
      {open && <div className="border-t border-slate-100 p-4">{children}</div>}
    </div>
  );
}

const when = (iso: string | null | undefined) => (iso ? new Date(iso).toLocaleDateString() : '—');
const capText = (v: PricingVersion) => (v.maximum_fee_minor === null ? 'No cap' : formatAccountLimitMoney(v.maximum_fee_minor, v.currency));

/** Every pricing version stored for THIS restaurant (read-only), newest first. The terms in force are shown by the card above it. */
function PricingHistory({ versions, currentId }: { versions: PricingVersion[]; currentId: string | null }) {
  const sorted = useMemo(() => [...versions].sort((a, b) => b.version - a.version), [versions]);
  return (
    <div className="rounded-xl border border-slate-200 bg-white p-4" data-testid="pricing-history">
      <h4 className="text-sm font-semibold text-slate-900">Pricing versions for this restaurant</h4>
      <p className="mb-3 text-xs text-slate-500">Earlier orders keep the terms they were created under. Changing a rate only affects orders created after its start.</p>
      {sorted.length === 0 ? (
        <p className="text-sm text-slate-500" data-testid="pricing-history-empty">No restaurant-specific version is stored. The platform terms apply and are stored at the restaurant's first order.</p>
      ) : (
        <div className="overflow-x-auto">
          <table className="w-full min-w-[34rem] text-left text-xs">
            <thead className="border-b border-slate-200 text-slate-500">
              <tr><th className="py-2 pr-3">Version</th><th className="pr-3">Rate</th><th className="pr-3">Maximum per order</th><th className="pr-3">Charged on</th><th className="pr-3">Starts</th><th className="pr-3">Ends</th><th>Status</th></tr>
            </thead>
            <tbody className="divide-y divide-slate-100">
              {sorted.map((v) => {
                const isCurrent = currentId === v.id;
                const scheduled = !isCurrent && new Date(v.effective_from).getTime() > Date.now();
                return (
                  <tr key={v.id} data-testid="pricing-version-row">
                    <td className="py-2 pr-3 font-bold text-slate-900">v{v.version}</td>
                    <td className="pr-3 font-semibold text-emerald-700">{v.percent}</td>
                    <td className="pr-3 text-slate-700">{capText(v)}</td>
                    <td className="pr-3 text-slate-600">{[...v.eligible_value_components].sort().join(' + ') || '—'}</td>
                    <td className="pr-3 text-slate-600">{when(v.effective_from)}</td>
                    <td className="pr-3 text-slate-600">{v.effective_until ? when(v.effective_until) : isCurrent ? 'No end date' : '—'}</td>
                    <td>{isCurrent ? <Badge variant="outline" className="border-emerald-300 bg-emerald-50 text-[10px] text-emerald-700">In force</Badge> : scheduled ? <Badge variant="outline" className="border-sky-300 bg-sky-50 text-[10px] text-sky-700">Scheduled</Badge> : <Badge variant="outline" className="text-[10px] text-slate-500">Replaced</Badge>}</td>
                  </tr>
                );
              })}
            </tbody>
          </table>
        </div>
      )}
    </div>
  );
}

/** Period for the activity lists (URL period/start/end, as on the old Restaurant Billing list). */
function PeriodBar({ label }: { label: string }) {
  const [params, setParams] = useSearchParams();
  const period = params.get('period') || 'current';
  const urlStart = params.get('start') || '';
  const urlEnd = params.get('end') || '';
  const [start, setStart] = useState(urlStart);
  const [end, setEnd] = useState(urlEnd);
  const [error, setError] = useState<string | null>(null);
  // Browser back/forward: the inputs follow the URL.
  useEffect(() => { setStart(urlStart); setEnd(urlEnd); }, [urlStart, urlEnd]);
  const apply = (next: string, s?: string, e?: string) => {
    const out = new URLSearchParams(params);
    out.set('period', next);
    if (next === 'custom' && s && e) { out.set('start', s); out.set('end', e); } else { out.delete('start'); out.delete('end'); }
    setError(null);
    setParams(out); // each period is a history entry, so back/forward restore it
  };
  const applyCustom = () => {
    if (!start || !end) return setError('Both start and end dates are required.');
    if (new Date(start) >= new Date(end)) return setError('End date must be after start date.');
    apply('custom', start, end);
  };
  return (
    <div className="space-y-2" role="group" aria-label="Activity period">
      <div className="flex flex-wrap items-center gap-2 text-xs">
        <span className="font-semibold text-slate-700">Period:</span>
        <span className="font-medium text-slate-900" data-testid="restaurant-billing-period-label">{label}</span>
        {(['current', 'previous', 'custom'] as const).map((p) => (
          <Button key={p} type="button" size="sm" variant={period === p ? 'default' : 'outline'} onClick={() => (p === 'custom' ? apply('custom', start, end) : apply(p))} className="h-7 text-xs">
            {p === 'current' ? 'Current Month' : p === 'previous' ? 'Previous Month' : 'Custom Range'}
          </Button>
        ))}
      </div>
      {period === 'custom' && (
        <div className="flex flex-wrap items-center gap-2 text-xs" data-testid="restaurant-billing-custom-range">
          <input type="date" aria-label="Period start date" value={start} onChange={(e) => setStart(e.target.value)} className="h-8 rounded-md border border-slate-200 px-2" />
          <span className="text-slate-400">to</span>
          <input type="date" aria-label="Period end date" value={end} onChange={(e) => setEnd(e.target.value)} className="h-8 rounded-md border border-slate-200 px-2" />
          <Button type="button" size="sm" onClick={applyCustom} className="h-8 text-xs">Apply Range</Button>
          <Button type="button" size="sm" variant="ghost" onClick={() => { setStart(''); setEnd(''); apply('current'); }} className="h-8 text-xs text-slate-500">Reset</Button>
          {error && <span className="text-rose-600" role="alert">{error}</span>}
        </div>
      )}
    </div>
  );
}

/**
 * One restaurant's financial profile on a full page: who it is and how it is billed, where its money stands, what it pays, what happened,
 * and the controls an administrator may use. Page sections, not tabs. A pay-as-you-go restaurant is explained from its wallet ledger; a
 * legacy weekly restaurant from its weekly bills, with no wallet screens of zeros. Everything is read from the existing admin endpoints.
 */
export function RestaurantFinanceProfile({ businessId }: { businessId: string }) {
  const location = useLocation();
  const navigate = useNavigate();
  const queryClient = useQueryClient();
  const [params] = useSearchParams();
  const period = useMemo(
    () => getFinancePeriodRange(params.get('period') || 'current', params.get('start') || '', params.get('end') || ''),
    [params],
  );

  const businessQuery = useQuery({ queryKey: ['admin-commercial-business', businessId], queryFn: () => commercialBillingAdminApi.business(businessId) });
  const accountLimitQuery = useQuery({ queryKey: ['admin-commercial-account-limit', businessId], queryFn: () => commercialBillingAdminApi.accountLimit(businessId) });
  const walletQuery = useQuery({ queryKey: ['admin-restaurant-wallet', businessId], queryFn: () => commercialBillingAdminApi.restaurantWallet(businessId) });
  const data = businessQuery.data;
  const wallet = walletQuery.data;
  const modelKnown = Boolean(wallet);
  const isPayg = wallet?.is_prepaid === true;

  const [selectedOrderId, setSelectedOrderId] = useState<string | null>(null);
  const orderQuery = useQuery({ queryKey: ['admin-commercial-order', businessId, selectedOrderId], queryFn: () => commercialBillingAdminApi.order(businessId, selectedOrderId!), enabled: !!selectedOrderId });
  const [selectedBillId, setSelectedBillId] = useState<string | null>(null);
  const billQuery = useQuery({ queryKey: ['admin-commercial-statement', businessId, selectedBillId], queryFn: () => commercialBillingAdminApi.statement(businessId, selectedBillId!), enabled: !!selectedBillId });

  // A link to #whatsapp (etc.) scrolls once the page has content.
  const hash = location.hash.replace('#', '');
  useEffect(() => {
    if (!hash || !data) return;
    document.getElementById(hash)?.scrollIntoView?.({ block: 'start' });
  }, [hash, data, modelKnown]);

  if (businessQuery.isLoading) {
    return <div className="space-y-4" data-testid="profile-loading"><Skeleton className="h-20 w-full rounded-xl" /><Skeleton className="h-40 w-full rounded-xl" /></div>;
  }
  if (businessQuery.isError || !data) {
    return (
      <div className="rounded-xl border border-rose-200 bg-rose-50 p-6 text-center text-rose-700" data-testid="profile-error">
        <AlertCircle className="mx-auto mb-2 h-8 w-8" />
        <p className="font-semibold">This restaurant's billing profile could not be loaded.</p>
        <Button variant="outline" size="sm" onClick={() => businessQuery.refetch()} className="mt-3"><RefreshCw className="mr-2 h-4 w-4" /> Retry</Button>
      </div>
    );
  }

  const freeTrial = data.overview.free_trial;
  const refreshAfterUpdate = () => {
    businessQuery.refetch();
    accountLimitQuery.refetch();
    queryClient.invalidateQueries({ queryKey: ['admin-commercial-businesses'] });
    queryClient.invalidateQueries({ queryKey: ['payg-detail', businessId] });
    queryClient.invalidateQueries({ queryKey: ['payg-restaurants'] });
  };
  const backTo = `/admin/finance?section=restaurants${wallet && !isPayg ? '&model=legacy' : ''}`;

  return (
    <div className="space-y-8" data-testid="restaurant-profile">
      <header className="space-y-3">
        <Link to={backTo} className="inline-flex items-center gap-1 text-sm font-medium text-emerald-700 hover:underline" data-testid="back-to-restaurants">
          <ArrowLeft className="h-4 w-4" aria-hidden="true" /> All restaurants
        </Link>
        <div className="flex flex-wrap items-start justify-between gap-3">
          <div className="min-w-0">
            <h2 className="text-2xl font-bold text-slate-900" data-testid="profile-name">{data.business.name}</h2>
            <p className="font-mono text-xs text-slate-500">{data.business.slug}</p>
          </div>
          <div className="flex flex-wrap items-center gap-2">
            {wallet && <BillingModeBadge mode={wallet.billing_mode} />}
            {freeTrial?.active && (
              <Badge variant="outline" className="border-sky-300 bg-sky-50 text-sky-700" data-testid="free-trial-badge">
                Free Trial · {freeTrial.days_remaining ?? 0} {freeTrial.days_remaining === 1 ? 'day' : 'days'} left
              </Badge>
            )}
            <Badge variant="outline" className={data.billing_status === 'active' ? 'border-emerald-300 bg-emerald-50 text-emerald-700' : 'bg-slate-100 text-slate-600'}>
              {data.billing_status === 'active' ? 'Billing active' : 'Billing paused'}
            </Badge>
          </div>
        </div>
        <nav aria-label="On this page" className="sticky top-0 z-10 -mx-1 flex gap-1 overflow-x-auto bg-slate-50/95 px-1 py-2 backdrop-blur" data-testid="profile-anchors">
          {ANCHORS.map((a) => (
            <a key={a.id} href={`#${a.id}`} className="whitespace-nowrap rounded-md px-3 py-1.5 text-sm font-medium text-slate-600 hover:bg-slate-100 hover:text-slate-900">{a.label}</a>
          ))}
        </nav>
      </header>

      {freeTrial?.active && <FreeTrialNotice freeTrial={freeTrial} feeRatePercent={data.overview.current_fee_rate?.configured ? data.overview.current_fee_rate.percent : null} />}

      <ProfileSection id="position" title="Financial position" purpose={isPayg ? 'The wallet, explained from its immutable ledger. Held funds are not spent; top-ups are not revenue.' : 'What this restaurant owes on its weekly bills.'}>
        {!modelKnown ? (walletQuery.isError ? <Empty testId="model-unknown">The billing model could not be read, so wallet and weekly-bill figures are not shown.</Empty> : <Skeleton className="h-32 w-full rounded-xl" />)
          : isPayg ? <WalletPositionSection businessId={businessId} />
            : <DetailOverviewTab data={data} accountLimitQuery={accountLimitQuery} />}
      </ProfileSection>

      <ProfileSection id="pricing" title="Pricing" purpose="The commission this restaurant is charged, where it comes from and when it applies. These are the server's terms, shown as stored.">
        {isPayg ? <CommissionTermsCard businessId={businessId} /> : (
          <div className="rounded-xl border border-slate-200 bg-white p-4 text-sm" data-testid="legacy-pricing-summary">
            <div className="flex flex-wrap justify-between gap-2"><span className="text-slate-600">Fee rate in force</span><span className="font-semibold text-slate-900" data-testid="pricing-fee-rate">{data.overview.current_fee_rate?.configured ? data.overview.current_fee_rate.percent : 'Not set'}</span></div>
            <div className="mt-1 flex flex-wrap justify-between gap-2"><span className="text-slate-600">In force since</span><span className="text-slate-900">{when(data.overview.current_fee_rate?.effective_from)}</span></div>
            {data.overview.pricing_explanation && <p className="mt-2 text-xs text-slate-500">{data.overview.pricing_explanation}</p>}
          </div>
        )}
        <PricingHistory versions={data.pricing_versions} currentId={data.current_pricing_version?.id ?? null} />
      </ProfileSection>

      <ProfileSection id="activity" title="Activity" purpose={isPayg ? 'Wallet movements, top-ups and the orders that were charged commission.' : 'Weekly bills, payments and the orders behind the fees.'}>
        <PeriodBar label={period.label} />
        {modelKnown && isPayg && (
          <>
            <Disclosure title="Wallet transactions and top-ups" defaultOpen testId="activity-wallet"><RestaurantWalletTab businessId={businessId} period={period} hidePosition /></Disclosure>
            <Disclosure title="Orders and commission" testId="activity-orders"><DetailOrdersTab businessId={businessId} onSelectOrder={setSelectedOrderId} onFreeTrial={Boolean(freeTrial?.active)} /></Disclosure>
            <Disclosure title="Earlier weekly bills and payments" hint="from before pay-as-you-go; kept for the record" testId="activity-legacy-history">
              <div className="space-y-4">
                <DetailWeeklyBillsTab businessId={businessId} onSelectBill={setSelectedBillId} />
                <DetailPaymentsTab businessId={businessId} onNavigateToFinancePayments={() => navigate(`/admin/finance?section=legacy&view=payments&business_id=${businessId}`)} />
              </div>
            </Disclosure>
          </>
        )}
        {modelKnown && !isPayg && (
          <>
            <Disclosure title="Weekly bills" defaultOpen testId="activity-bills"><DetailWeeklyBillsTab businessId={businessId} onSelectBill={setSelectedBillId} /></Disclosure>
            <Disclosure title="Payments" testId="activity-payments">
              <DetailPaymentsTab businessId={businessId} onNavigateToFinancePayments={() => navigate(`/admin/finance?section=legacy&view=payments&business_id=${businessId}`)} />
            </Disclosure>
            <Disclosure title="Orders and fees" testId="activity-orders"><DetailOrdersTab businessId={businessId} onSelectOrder={setSelectedOrderId} onFreeTrial={Boolean(freeTrial?.active)} /></Disclosure>
            <Disclosure title="Wallet history" hint="read-only; this restaurant is not billed from a wallet" testId="activity-wallet-history"><RestaurantWalletTab businessId={businessId} period={period} hidePosition /></Disclosure>
          </>
        )}
        {!modelKnown && !walletQuery.isError && <Skeleton className="h-24 w-full rounded-xl" />}
      </ProfileSection>

      <ProfileSection id="whatsapp" title="WhatsApp" purpose="Observed message usage and the Meta billing owner a SuperAdmin recorded. Estimates, not an invoice.">
        <WhatsAppSection businessId={businessId} />
      </ProfileSection>

      <ProfileSection id="controls" title="Account controls" purpose="Change billing status, the fee rate or the account limit. Each change asks for a reason and is recorded in the audit history.">
        <DetailSettingsTab businessId={businessId} data={data} accountLimitQuery={accountLimitQuery} omitHistory onUpdateSuccess={refreshAfterUpdate} />
        {isPayg && (
          <Disclosure title="Commercial access and features" hint="read-only" testId="controls-access">
            <div className="space-y-4"><AccessSection businessId={businessId} /><FeaturesSection businessId={businessId} /></div>
          </Disclosure>
        )}
      </ProfileSection>

      <ProfileSection id="history" title="Audit history" purpose="Every audited billing action for this restaurant, newest first.">
        {isPayg && <Disclosure title="Contribution after estimated costs" hint="estimates" testId="history-contribution"><ContributionSection businessId={businessId} /></Disclosure>}
        <HistorySection businessId={businessId} />
      </ProfileSection>

      {selectedOrderId && orderQuery.data && <CommercialOrderDrawer order={orderQuery.data} onClose={() => setSelectedOrderId(null)} />}
      {selectedBillId && billQuery.data && <WeeklyBillDetailDialog statement={billQuery.data} onClose={() => setSelectedBillId(null)} />}
    </div>
  );
}
