import React, { useState, useMemo } from 'react';
import { useQuery, useMutation, useQueryClient } from '@tanstack/react-query';
import { useNavigate, useSearchParams } from 'react-router-dom';
import {
  AlertCircle,
  ArrowRight,
  ArrowUpRight,
  CheckCircle2,
  Clock,
  ExternalLink,
  Eye,
  FileText,
  History,
  Info,
  Loader2,
  Percent,
  Receipt,
  RefreshCw,
  Search,
  Settings,
  ShieldAlert,
  Wallet,
  X,
} from 'lucide-react';
import { toast } from 'sonner';
import { Badge } from '../../../components/ui/badge';
import { Button } from '../../../components/ui/button';
import {
  Dialog,
  DialogContent,
  DialogDescription,
  DialogFooter,
  DialogHeader,
  DialogTitle,
} from '../../../components/ui/dialog';
import { Input } from '../../../components/ui/input';
import {
  Sheet,
  SheetContent,
  SheetDescription,
  SheetHeader,
  SheetTitle,
} from '../../../components/ui/sheet';
import { Tabs, TabsContent, TabsList, TabsTrigger } from '../../../components/ui/tabs';
import { Skeleton } from '../../../components/ui/skeleton';
import {
  commercialBillingAdminApi,
  percentToBasisPoints,
  parseDecimalToMinor,
  type CommercialBusiness,
  type BusinessDetailResponse,
  type BusinessDetailOverview,
  type CommercialAccountLimitPayload,
  type OrderEntry,
  type OrderDetail,
  type Statement,
  type PricingVersion,
  type CommercialPayment,
} from '../api/commercialBillingAdminApi';
import { CommercialOrderDrawer } from '../components/CommercialOrderDrawer';
import {
  AccountProtectionOverviewCard,
  AccountProtectionSettingsSection,
} from './AccountProtectionSection';
import { WeeklyBillDetailDialog } from './WeeklyBillDetailDialog';
import { getFinancePeriodRange } from './financePeriod';
import { PrepaidRestaurantPanel } from './payg/PrepaidRestaurantPanel';
import { BillingModeBadge, RestaurantWalletTab, WalletPositionCards } from './RestaurantWalletTab';

interface RestaurantBillingDetailSheetProps {
  businessId: string | null;
  onClose: () => void;
}

export function RestaurantBillingDetailSheet({ businessId, onClose }: RestaurantBillingDetailSheetProps) {
  const navigate = useNavigate();
  const [searchParams, setSearchParams] = useSearchParams();
  const queryClient = useQueryClient();

  const activeTab = searchParams.get('detail_tab') || 'overview';

  const handleTabChange = (tab: string) => {
    const next = new URLSearchParams(searchParams);
    next.set('detail_tab', tab);
    setSearchParams(next, { replace: true });
  };

  const businessQuery = useQuery({
    queryKey: ['admin-commercial-business', businessId],
    queryFn: () => commercialBillingAdminApi.business(businessId!),
    enabled: !!businessId,
  });

  const accountLimitQuery = useQuery({
    queryKey: ['admin-commercial-account-limit', businessId],
    queryFn: () => commercialBillingAdminApi.accountLimit(businessId!),
    enabled: !!businessId,
  });

  const businessData = businessQuery.data;

  // Billing mode + wallet position (read-only). Shared query key with the Wallet tab, so it is fetched once.
  const walletQuery = useQuery({
    queryKey: ['admin-restaurant-wallet', businessId],
    queryFn: () => commercialBillingAdminApi.restaurantWallet(businessId!),
    enabled: !!businessId,
  });
  const walletData = walletQuery.data;

  // The Restaurant Billing activity period (URL period/start/end), so the Wallet tab's period totals match the list.
  const periodParam = searchParams.get('period') || 'current';
  const periodStartParam = searchParams.get('start') || '';
  const periodEndParam = searchParams.get('end') || '';
  const activityPeriod = useMemo(
    () => getFinancePeriodRange(periodParam, periodStartParam, periodEndParam),
    [periodParam, periodStartParam, periodEndParam],
  );

  // Selected Order for drawer
  const [selectedOrderId, setSelectedOrderId] = useState<string | null>(null);
  const selectedOrderQuery = useQuery({
    queryKey: ['admin-commercial-order', businessId, selectedOrderId],
    queryFn: () => commercialBillingAdminApi.order(businessId!, selectedOrderId!),
    enabled: !!businessId && !!selectedOrderId,
  });

  // Selected Weekly Bill for drawer
  const [selectedBillId, setSelectedBillId] = useState<string | null>(null);
  const selectedBillQuery = useQuery({
    queryKey: ['admin-commercial-statement', businessId, selectedBillId],
    queryFn: () => commercialBillingAdminApi.statement(businessId!, selectedBillId!),
    enabled: !!businessId && !!selectedBillId,
  });

  if (!businessId) return null;

  return (
    <Sheet open={!!businessId} onOpenChange={(open) => !open && onClose()}>
      <SheetContent className="w-full sm:max-w-3xl overflow-y-auto p-0 flex flex-col">
        {/* Header */}
        <div className="border-b border-slate-200 bg-white px-6 py-5 sticky top-0 z-10">
          <div className="flex items-start justify-between">
            <div>
              <div className="flex items-center gap-2">
                <span className="text-xs font-bold uppercase tracking-wider text-emerald-600">Restaurant Billing</span>
                <span className="text-slate-300">·</span>
                <span className="font-mono text-xs text-slate-500">{businessData?.business?.slug || '...'}</span>
              </div>
              <h2 className="mt-1 text-xl font-bold text-slate-900">
                {businessData?.business?.name || 'Restaurant Billing Detail'}
              </h2>
            </div>
            <div className="flex items-center gap-2">
              {walletData && <BillingModeBadge mode={walletData.billing_mode} />}
              {businessData?.overview?.free_trial?.active && (
                <Badge variant="outline" className="border-sky-300 bg-sky-50 text-sky-700" data-testid="free-trial-badge">
                  Free Trial &middot; {daysLeftLabel(businessData.overview.free_trial.days_remaining)}
                </Badge>
              )}
              {businessData?.billing_status && (
                <Badge
                  variant={businessData.billing_status === 'active' ? 'outline' : 'secondary'}
                  className={businessData.billing_status === 'active' ? 'border-emerald-300 bg-emerald-50 text-emerald-700' : 'bg-slate-100 text-slate-600'}
                >
                  {businessData.billing_status === 'active' ? 'Billing Active' : 'Billing Paused'}
                </Badge>
              )}
            </div>
          </div>

          <Tabs value={activeTab} onValueChange={handleTabChange} className="mt-4">
            <TabsList className="h-auto w-full flex-wrap justify-start bg-slate-100/90">
              <TabsTrigger value="overview" className="text-xs font-medium">Overview</TabsTrigger>
              <TabsTrigger value="orders" className="text-xs font-medium">Orders</TabsTrigger>
              <TabsTrigger value="bills" className="text-xs font-medium">Weekly Bills</TabsTrigger>
              <TabsTrigger value="payments" className="text-xs font-medium">Payments</TabsTrigger>
              <TabsTrigger value="wallet" className="text-xs font-medium">Wallet</TabsTrigger>
              {/* Kept mounted while the wallet loads (and when it is the open tab): a Radix tab list focuses its first trigger when the sheet
                  opens and would otherwise switch a deep link to the PAYG tab back to Overview before the wallet answers. */}
              {(walletData?.is_prepaid || activeTab === 'payg') && <TabsTrigger value="payg" className="text-xs font-medium">PAYG</TabsTrigger>}
              <TabsTrigger value="settings" className="text-xs font-medium">Settings</TabsTrigger>
            </TabsList>
          </Tabs>
        </div>

        {/* Tab Contents */}
        <div className="flex-1 p-6">
          {businessQuery.isLoading ? (
            <div className="space-y-4">
              <Skeleton className="h-24 w-full rounded-xl" />
              <div className="grid grid-cols-2 gap-4">
                <Skeleton className="h-20 w-full rounded-xl" />
                <Skeleton className="h-20 w-full rounded-xl" />
              </div>
            </div>
          ) : businessQuery.isError ? (
            <div className="rounded-xl border border-rose-200 bg-rose-50 p-6 text-center text-rose-700">
              <AlertCircle className="mx-auto h-8 w-8 mb-2" />
              <p className="font-semibold">Failed to load restaurant billing details</p>
              <Button variant="outline" size="sm" onClick={() => businessQuery.refetch()} className="mt-3">
                <RefreshCw className="mr-2 h-4 w-4" /> Retry
              </Button>
            </div>
          ) : (
            <>
              {businessData?.overview?.free_trial?.active && (
                <FreeTrialNotice
                  freeTrial={businessData.overview.free_trial}
                  feeRatePercent={businessData.overview.current_fee_rate?.configured ? businessData.overview.current_fee_rate.percent : null}
                />
              )}
              {activeTab === 'overview' && walletData?.is_prepaid && (
                <div className="mb-6 space-y-2" data-testid="overview-wallet-position">
                  <div className="text-xs font-semibold uppercase tracking-wider text-slate-500">Prepaid wallet</div>
                  <WalletPositionCards wallet={walletData.wallet} />
                </div>
              )}
              {activeTab === 'overview' && businessData && (
                <DetailOverviewTab
                  data={businessData}
                  accountLimitQuery={accountLimitQuery}
                />
              )}
              {activeTab === 'orders' && (
                <DetailOrdersTab
                  businessId={businessId}
                  onSelectOrder={(id) => setSelectedOrderId(id)}
                  onFreeTrial={Boolean(businessData?.overview?.free_trial?.active)}
                />
              )}
              {activeTab === 'bills' && (
                <DetailWeeklyBillsTab
                  businessId={businessId}
                  onSelectBill={(id) => setSelectedBillId(id)}
                />
              )}
              {activeTab === 'payments' && (
                <DetailPaymentsTab
                  businessId={businessId}
                  onNavigateToFinancePayments={() => {
                    onClose();
                    navigate(`/admin/finance?section=payments&business_id=${businessId}`);
                  }}
                />
              )}
              {activeTab === 'payg' && walletData?.is_prepaid !== false && <PrepaidRestaurantPanel businessId={businessId} />}
              {activeTab === 'payg' && walletData?.is_prepaid === false && (
                <p className="rounded-xl border border-dashed border-slate-200 p-6 text-center text-sm text-slate-500" data-testid="payg-tab-legacy">This restaurant is on legacy weekly billing and has no pay-as-you-go wallet.</p>
              )}
              {activeTab === 'wallet' && <RestaurantWalletTab businessId={businessId} period={activityPeriod} />}
              {activeTab === 'settings' && businessData && (
                <DetailSettingsTab
                  businessId={businessId}
                  data={businessData}
                  accountLimitQuery={accountLimitQuery}
                  onUpdateSuccess={() => {
                    businessQuery.refetch();
                    accountLimitQuery.refetch();
                    queryClient.invalidateQueries({ queryKey: ['admin-commercial-businesses'] });
                  }}
                />
              )}
            </>
          )}
        </div>

        {/* Order Details Drawer */}
        {selectedOrderId && selectedOrderQuery.data && (
          <CommercialOrderDrawer
            order={selectedOrderQuery.data}
            onClose={() => setSelectedOrderId(null)}
          />
        )}

        {/* Weekly Bill Details Dialog */}
        {selectedBillId && selectedBillQuery.data && (
          <WeeklyBillDetailDialog
            statement={selectedBillQuery.data}
            onClose={() => setSelectedBillId(null)}
          />
        )}
      </SheetContent>
    </Sheet>
  );
}

// ==========================================
// 1. DETAIL OVERVIEW TAB
// ==========================================
function DetailOverviewTab({
  data,
  accountLimitQuery,
}: {
  data: BusinessDetailResponse;
  accountLimitQuery: {
    data?: CommercialAccountLimitPayload;
    isLoading: boolean;
    isError: boolean;
    refetch: () => void;
  };
}) {
  const { overview, billing_status } = data;
  const currentWeek = overview.current_week;
  const receivables = overview.receivables;

  return (
    <div className="space-y-6">
      {/* Authoritative Receivable Cards */}
      <div className="grid grid-cols-1 sm:grid-cols-3 gap-3">
        <div className="rounded-xl border border-slate-200 bg-slate-50/60 p-4">
          <div className="flex items-center justify-between text-xs font-semibold text-slate-500 uppercase tracking-wider">
            <span>Current Week Fee</span>
            <Badge variant="outline" className="border-blue-200 bg-blue-50 text-[10px] text-blue-700">Estimated</Badge>
          </div>
          <div className="mt-2 text-2xl font-bold text-slate-900" data-testid="detail-current-week-fee">
            {currentWeek?.estimated_fee?.formatted || 'Rs. 0.00'}
          </div>
          <p className="mt-1 text-xs text-slate-500">
            {currentWeek ? `${currentWeek.billable_orders} orders · ${currentWeek.billable_sales.formatted} sales` : 'No current week activity'}
          </p>
        </div>

        <div className="rounded-xl border border-slate-200 bg-slate-50/60 p-4">
          <div className="flex items-center justify-between text-xs font-semibold text-slate-500 uppercase tracking-wider">
            <span>Amount Due</span>
            <Badge variant="outline" className="border-slate-200 bg-slate-100 text-[10px] text-slate-600">All-time</Badge>
          </div>
          <div className="mt-2 text-2xl font-bold text-slate-900" data-testid="detail-amount-due">
            {receivables?.amount_due?.formatted || 'Rs. 0.00'}
          </div>
          <p className="mt-1 text-xs text-slate-500">
            {receivables?.outstanding_statement_count ?? 0} outstanding finalized bills
          </p>
        </div>

        <div className={`rounded-xl border p-4 ${receivables && receivables.overdue.minor > 0 ? 'border-rose-200 bg-rose-50/30' : 'border-slate-200 bg-slate-50/60'}`}>
          <div className="flex items-center justify-between text-xs font-semibold text-slate-500 uppercase tracking-wider">
            <span>Overdue</span>
            {receivables && receivables.overdue.minor > 0 ? (
              <Badge variant="outline" className="border-rose-300 bg-rose-50 text-[10px] text-rose-700">Needs Action</Badge>
            ) : (
              <Badge variant="outline" className="border-emerald-300 bg-emerald-50 text-[10px] text-emerald-700">Current</Badge>
            )}
          </div>
          <div className={`mt-2 text-2xl font-bold ${receivables && receivables.overdue.minor > 0 ? 'text-rose-700' : 'text-slate-900'}`} data-testid="detail-overdue">
            {receivables?.overdue?.formatted || 'Rs. 0.00'}
          </div>
          <p className="mt-1 text-xs text-slate-500">
            {receivables?.overdue_statement_count ?? 0} bills past due date
          </p>
        </div>
      </div>

      {/* Account Protection Compact Summary */}
      <AccountProtectionOverviewCard
        payload={accountLimitQuery.data}
        isLoading={accountLimitQuery.isLoading}
        isError={accountLimitQuery.isError}
        onRetry={() => accountLimitQuery.refetch()}
      />

      {/* Secondary Parameters */}
      <div className="rounded-xl border border-slate-200 bg-white p-5 space-y-4">
        <h4 className="text-xs font-bold uppercase tracking-wider text-slate-500">Commercial Summary</h4>
        <div className="grid grid-cols-2 gap-y-3 gap-x-6 text-sm">
          <div className="flex justify-between border-b border-slate-100 pb-2">
            <span className="text-slate-500">Current Fee Rate:</span>
            <span className="font-semibold text-slate-900" data-testid="detail-fee-rate">
              {overview.free_trial?.active
                ? `Free trial (no fee)${overview.current_fee_rate?.configured && overview.current_fee_rate.percent ? `, then ${overview.current_fee_rate.percent}` : ''}`
                : overview.current_fee_rate?.percent || 'Not configured'}
            </span>
          </div>
          <div className="flex justify-between border-b border-slate-100 pb-2">
            <span className="text-slate-500">Billing Status:</span>
            <span className="font-semibold text-slate-900 capitalize" data-testid="detail-billing-status">
              {billing_status}
            </span>
          </div>
          <div className="flex justify-between border-b border-slate-100 pb-2">
            <span className="text-slate-500">Next Due Date:</span>
            <span className="font-semibold text-slate-900">
              {receivables?.next_due_at ? new Date(receivables.next_due_at).toLocaleDateString() : 'None'}
            </span>
          </div>
          <div className="flex justify-between border-b border-slate-100 pb-2">
            <span className="text-slate-500">Pricing Effective From:</span>
            <span className="font-semibold text-slate-900">
              {overview.current_fee_rate?.effective_from ? new Date(overview.current_fee_rate.effective_from).toLocaleDateString() : '—'}
            </span>
          </div>
        </div>

        {overview.pricing_explanation && (
          <div className="rounded-lg bg-slate-50 p-3 text-xs text-slate-600 flex items-start gap-2">
            <Info className="h-4 w-4 text-slate-400 shrink-0 mt-0.5" />
            <p>{overview.pricing_explanation}</p>
          </div>
        )}
      </div>
    </div>
  );
}

// ==========================================
// FREE TRIAL CLARIFICATION
// ==========================================
type FreeTrialInfo = NonNullable<BusinessDetailOverview['free_trial']>;

const daysLeftLabel = (days: number | null) => `${days ?? 0} ${days === 1 ? 'day' : 'days'} left`;

/** Why every fee on this restaurant is zero right now (so nobody mistakes it for a billing error). */
export function FreeTrialNotice({ freeTrial, feeRatePercent }: { freeTrial: FreeTrialInfo; feeRatePercent: string | null }) {
  const endsOn = freeTrial.ends_at ? new Date(freeTrial.ends_at).toLocaleDateString() : null;
  return (
    <div
      data-testid="free-trial-notice"
      className="mb-5 flex items-start gap-3 rounded-xl border border-sky-200 bg-sky-50 p-4 text-sky-900"
    >
      <Info className="mt-0.5 h-5 w-5 shrink-0 text-sky-600" />
      <div className="space-y-1 text-xs leading-relaxed sm:text-sm">
        <p className="font-bold">
          This restaurant is on a free trial &middot; {daysLeftLabel(freeTrial.days_remaining)}
          {endsOn ? ` (ends ${endsOn})` : ''}
        </p>
        <p>
          OrderPilot does not charge anything during the trial, so the 0.00% rate and Rs. 0.00 fees you see on its orders
          are expected, not a billing mistake.{' '}
          {feeRatePercent
            ? `Pay As You Go fees (${feeRatePercent} of eligible order value) start after the trial ends.`
            : 'Pay As You Go fees start after the trial ends, once a fee rate is set.'}
        </p>
      </div>
    </div>
  );
}

// ==========================================
// 2. DETAIL ORDERS TAB
// ==========================================
function DetailOrdersTab({
  businessId,
  onSelectOrder,
  onFreeTrial = false,
}: {
  businessId: string;
  onSelectOrder: (orderId: string) => void;
  /** The restaurant is on its free trial: a zero fee is expected and is labelled as such. */
  onFreeTrial?: boolean;
}) {
  const [page, setPage] = useState(1);
  const [search, setSearch] = useState('');
  const [status, setStatus] = useState('');
  const [source, setSource] = useState('');

  const filters = {
    page,
    search: search || undefined,
    billing_status: status || undefined,
    source: source || undefined,
  };

  const ordersQuery = useQuery({
    queryKey: ['admin-commercial-orders', businessId, filters],
    queryFn: () => commercialBillingAdminApi.orders(businessId, filters),
  });

  const orders = ordersQuery.data?.data || [];
  const meta = ordersQuery.data?.meta;

  return (
    <div className="space-y-4">
      <div className="flex flex-wrap items-center gap-2">
        <div className="relative min-w-44 flex-1">
          <Search className="absolute left-3 top-2.5 h-3.5 w-3.5 text-slate-400" />
          <Input
            value={search}
            onChange={(e) => { setSearch(e.target.value); setPage(1); }}
            placeholder="Search order number..."
            className="pl-8 h-8 text-xs"
          />
        </div>
        <select
          value={status}
          onChange={(e) => { setStatus(e.target.value); setPage(1); }}
          className="h-8 rounded-lg border border-slate-200 bg-white px-2.5 text-xs text-slate-700"
        >
          <option value="">All statuses</option>
          <option value="charged">Charged</option>
          <option value="excluded">Excluded</option>
          <option value="pending">Pending</option>
        </select>
        <select
          value={source}
          onChange={(e) => { setSource(e.target.value); setPage(1); }}
          className="h-8 rounded-lg border border-slate-200 bg-white px-2.5 text-xs text-slate-700"
        >
          <option value="">All sources</option>
          <option value="web">Web</option>
          <option value="whatsapp_ai">WhatsApp AI</option>
          <option value="table_qr">Table QR</option>
          <option value="manual">Manual</option>
          <option value="admin">Admin</option>
        </select>
      </div>

      <div className="overflow-x-auto rounded-xl border border-slate-200 bg-white">
        <table className="w-full text-left text-xs">
          <thead className="bg-slate-50 text-slate-500 font-semibold border-b border-slate-200">
            <tr>
              <th className="p-3">Order Number</th>
              <th className="p-3">Source</th>
              <th className="p-3">Billable Sales</th>
              <th className="p-3">Rate</th>
              <th className="p-3">OrderPilot Fee</th>
              <th className="p-3">Status</th>
              <th className="p-3 text-right">Action</th>
            </tr>
          </thead>
          <tbody className="divide-y divide-slate-100">
            {ordersQuery.isLoading ? (
              <tr>
                <td colSpan={7} className="p-8 text-center text-slate-500">
                  <Loader2 className="mx-auto h-5 w-5 animate-spin" />
                </td>
              </tr>
            ) : orders.length === 0 ? (
              <tr>
                <td colSpan={7} className="p-8 text-center text-slate-500">
                  No orders found.
                </td>
              </tr>
            ) : (
              orders.map((order) => (
                <tr key={order.id} className="hover:bg-slate-50/80">
                  <td className="p-3 font-semibold text-slate-900">
                    {order.order_number}
                    <div className="text-[10px] font-normal text-slate-400">
                      {order.date ? new Date(order.date).toLocaleDateString() : '—'}
                    </div>
                  </td>
                  <td className="p-3 text-slate-600 capitalize">{order.source_label}</td>
                  <td className="p-3 font-medium text-slate-900">{order.eligible_value.formatted}</td>
                  <td className="p-3 text-slate-600">{order.applied_rate?.percent || '—'}</td>
                  <td className="p-3 font-semibold text-slate-900">
                    {order.fee.formatted}
                    {onFreeTrial && order.fee.minor === 0 && (
                      <div className="text-[10px] font-medium text-sky-600" data-testid="order-free-trial-tag">Free trial: no fee</div>
                    )}
                  </td>
                  <td className="p-3">
                    <Badge
                      variant="outline"
                      className={
                        order.billing_status === 'charged'
                          ? 'border-emerald-300 bg-emerald-50 text-emerald-700'
                          : order.billing_status === 'excluded'
                          ? 'border-slate-200 bg-slate-100 text-slate-600'
                          : 'border-amber-300 bg-amber-50 text-amber-700'
                      }
                    >
                      {order.billing_status}
                    </Badge>
                  </td>
                  <td className="p-3 text-right">
                    <Button
                      type="button"
                      size="sm"
                      variant="ghost"
                      onClick={() => onSelectOrder(order.id)}
                      className="h-7 px-2 text-xs"
                    >
                      <Eye className="h-3.5 w-3.5 mr-1" /> View
                    </Button>
                  </td>
                </tr>
              ))
            )}
          </tbody>
        </table>
      </div>

      {meta && meta.last_page > 1 && (
        <div className="flex items-center justify-between text-xs text-slate-500 pt-2">
          <span>Page {meta.current_page} of {meta.last_page} ({meta.total} orders)</span>
          <div className="flex gap-1">
            <Button
              type="button"
              size="sm"
              variant="outline"
              disabled={page <= 1}
              onClick={() => setPage(page - 1)}
              className="h-7 text-xs"
            >
              Previous
            </Button>
            <Button
              type="button"
              size="sm"
              variant="outline"
              disabled={page >= meta.last_page}
              onClick={() => setPage(page + 1)}
              className="h-7 text-xs"
            >
              Next
            </Button>
          </div>
        </div>
      )}
    </div>
  );
}

// ==========================================
// 3. DETAIL WEEKLY BILLS TAB
// ==========================================
function DetailWeeklyBillsTab({
  businessId,
  onSelectBill,
}: {
  businessId: string;
  onSelectBill: (billId: string) => void;
}) {
  const [page, setPage] = useState(1);
  const [status, setStatus] = useState('');
  const [collectionStatus, setCollectionStatus] = useState('');
  const [outstandingOnly, setOutstandingOnly] = useState(false);

  const filters = {
    page,
    status: status || undefined,
    collection_status: collectionStatus || undefined,
    outstanding_only: outstandingOnly || undefined,
  };

  const statementsQuery = useQuery({
    queryKey: ['admin-commercial-statements', businessId, filters],
    queryFn: () => commercialBillingAdminApi.statements(businessId, filters),
  });

  const bills = statementsQuery.data?.data || [];
  const meta = statementsQuery.data?.meta;

  return (
    <div className="space-y-4">
      <div className="flex flex-wrap items-center gap-2">
        <select
          value={status}
          onChange={(e) => { setStatus(e.target.value); setPage(1); }}
          className="h-8 rounded-lg border border-slate-200 bg-white px-2.5 text-xs text-slate-700"
        >
          <option value="">All bill statuses</option>
          <option value="finalized">Finalized</option>
          <option value="open">Open</option>
        </select>
        <select
          value={collectionStatus}
          onChange={(e) => { setCollectionStatus(e.target.value); setPage(1); }}
          className="h-8 rounded-lg border border-slate-200 bg-white px-2.5 text-xs text-slate-700"
        >
          <option value="">All payment statuses</option>
          <option value="unpaid">Unpaid</option>
          <option value="partial">Partial</option>
          <option value="paid">Paid</option>
        </select>
        <label className="flex items-center gap-2 text-xs text-slate-700 cursor-pointer ml-2">
          <input
            type="checkbox"
            checked={outstandingOnly}
            onChange={(e) => { setOutstandingOnly(e.target.checked); setPage(1); }}
            className="rounded border-slate-300 text-brand-primary"
          />
          Remaining balance only
        </label>
      </div>

      <div className="overflow-x-auto rounded-xl border border-slate-200 bg-white">
        <table className="w-full text-left text-xs">
          <thead className="bg-slate-50 text-slate-500 font-semibold border-b border-slate-200">
            <tr>
              <th className="p-3">Weekly Bill #</th>
              <th className="p-3">Period</th>
              <th className="p-3">Billable Sales</th>
              <th className="p-3">OrderPilot Fee</th>
              <th className="p-3">Amount Due</th>
              <th className="p-3">Remaining</th>
              <th className="p-3">Status</th>
              <th className="p-3">Due Date</th>
              <th className="p-3 text-right">Action</th>
            </tr>
          </thead>
          <tbody className="divide-y divide-slate-100">
            {statementsQuery.isLoading ? (
              <tr>
                <td colSpan={9} className="p-8 text-center text-slate-500">
                  <Loader2 className="mx-auto h-5 w-5 animate-spin" />
                </td>
              </tr>
            ) : bills.length === 0 ? (
              <tr>
                <td colSpan={9} className="p-8 text-center text-slate-500">
                  No weekly bills found.
                </td>
              </tr>
            ) : (
              bills.map((bill) => (
                <tr key={bill.id} className="hover:bg-slate-50/80">
                  <td className="p-3 font-semibold text-slate-900">{bill.statement_number}</td>
                  <td className="p-3 text-slate-600">
                    {new Date(bill.period.start).toLocaleDateString()} - {new Date(bill.period.end).toLocaleDateString()}
                  </td>
                  <td className="p-3 font-medium text-slate-900">{bill.eligible_order_value.formatted}</td>
                  <td className="p-3 font-medium text-slate-900">{bill.gross_fee.formatted}</td>
                  <td className="p-3 font-semibold text-slate-900">{bill.final_payable.formatted}</td>
                  <td className={`p-3 font-semibold ${bill.outstanding.minor > 0 ? 'text-amber-700' : 'text-slate-500'}`}>
                    {bill.outstanding.formatted}
                  </td>
                  <td className="p-3">
                    <Badge
                      variant="outline"
                      className={
                        bill.statement_status === 'finalized'
                          ? 'border-emerald-300 bg-emerald-50 text-emerald-700'
                          : 'border-slate-200 bg-slate-100 text-slate-600'
                      }
                    >
                      {bill.statement_status}
                    </Badge>
                  </td>
                  <td className="p-3 text-slate-600">
                    {bill.due_at ? new Date(bill.due_at).toLocaleDateString() : '—'}
                  </td>
                  <td className="p-3 text-right">
                    <Button
                      type="button"
                      size="sm"
                      variant="ghost"
                      onClick={() => onSelectBill(bill.id)}
                      className="h-7 px-2 text-xs"
                    >
                      <Eye className="h-3.5 w-3.5 mr-1" /> Inspect
                    </Button>
                  </td>
                </tr>
              ))
            )}
          </tbody>
        </table>
      </div>

      {meta && meta.last_page > 1 && (
        <div className="flex items-center justify-between text-xs text-slate-500 pt-2">
          <span>Page {meta.current_page} of {meta.last_page}</span>
          <div className="flex gap-1">
            <Button
              type="button"
              size="sm"
              variant="outline"
              disabled={page <= 1}
              onClick={() => setPage(page - 1)}
              className="h-7 text-xs"
            >
              Previous
            </Button>
            <Button
              type="button"
              size="sm"
              variant="outline"
              disabled={page >= meta.last_page}
              onClick={() => setPage(page + 1)}
              className="h-7 text-xs"
            >
              Next
            </Button>
          </div>
        </div>
      )}
    </div>
  );
}

// ==========================================
// 4. DETAIL PAYMENTS TAB
// ==========================================
function DetailPaymentsTab({
  businessId,
  onNavigateToFinancePayments,
}: {
  businessId: string;
  onNavigateToFinancePayments: () => void;
}) {
  const [page, setPage] = useState(1);

  const paymentsQuery = useQuery({
    queryKey: ['admin-commercial-business-payments', businessId, page],
    queryFn: () => commercialBillingAdminApi.payments({ business_id: businessId, page, per_page: 10 }),
  });

  const payments = paymentsQuery.data?.data || [];
  const meta = paymentsQuery.data?.meta;

  const getStatusBadge = (status: string) => {
    switch (status) {
      case 'verified':
        return <Badge variant="outline" className="border-emerald-300 bg-emerald-50 text-emerald-700">Verified</Badge>;
      case 'pending_verification':
        return <Badge variant="outline" className="border-amber-300 bg-amber-50 text-amber-700">Pending review</Badge>;
      case 'rejected':
        return <Badge variant="outline" className="border-rose-300 bg-rose-50 text-rose-700">Rejected</Badge>;
      case 'reversed':
        return <Badge variant="outline" className="border-slate-300 bg-slate-100 text-slate-600">Reversed</Badge>;
      default:
        return <Badge variant="outline">{status}</Badge>;
    }
  };

  return (
    <div className="space-y-4">
      <div className="flex items-center justify-between rounded-xl border border-slate-200 bg-slate-50/70 p-3">
        <div className="text-xs text-slate-600">
          Payment claims are reviewed and verified in the central Finance Payments queue.
        </div>
        <Button
          type="button"
          size="sm"
          onClick={onNavigateToFinancePayments}
          className="h-8 text-xs font-medium"
        >
          Review in Payments <ArrowUpRight className="ml-1 h-3.5 w-3.5" />
        </Button>
      </div>

      <div className="overflow-x-auto rounded-xl border border-slate-200 bg-white">
        <table className="w-full text-left text-xs">
          <thead className="bg-slate-50 text-slate-500 font-semibold border-b border-slate-200">
            <tr>
              <th className="p-3">Submitted</th>
              <th className="p-3">Amount</th>
              <th className="p-3">Method</th>
              <th className="p-3">Reference</th>
              <th className="p-3">Proof</th>
              <th className="p-3">Status</th>
            </tr>
          </thead>
          <tbody className="divide-y divide-slate-100">
            {paymentsQuery.isLoading ? (
              <tr>
                <td colSpan={6} className="p-8 text-center text-slate-500">
                  <Loader2 className="mx-auto h-5 w-5 animate-spin" />
                </td>
              </tr>
            ) : payments.length === 0 ? (
              <tr>
                <td colSpan={6} className="p-8 text-center text-slate-500">
                  No payment claims submitted for this restaurant yet.
                </td>
              </tr>
            ) : (
              payments.map((payment) => (
                <tr key={payment.id} className="hover:bg-slate-50/80">
                  <td className="p-3 text-slate-600">
                    {new Date(payment.submitted_at).toLocaleDateString()}
                  </td>
                  <td className="p-3 font-semibold text-slate-900">{payment.amount.formatted}</td>
                  <td className="p-3 text-slate-700 capitalize">{payment.payment_method.replace('_', ' ')}</td>
                  <td className="p-3 font-mono text-slate-600">{payment.external_reference || '—'}</td>
                  <td className="p-3">
                    {payment.has_proof ? (
                      <Badge variant="outline" className="border-blue-200 bg-blue-50 text-blue-700 text-[10px]">
                        Attached
                      </Badge>
                    ) : (
                      <span className="text-slate-400">None</span>
                    )}
                  </td>
                  <td className="p-3">{getStatusBadge(payment.status)}</td>
                </tr>
              ))
            )}
          </tbody>
        </table>
      </div>

      {meta && meta.last_page > 1 && (
        <div className="flex items-center justify-between text-xs text-slate-500 pt-2">
          <span>Page {meta.current_page} of {meta.last_page}</span>
          <div className="flex gap-1">
            <Button
              type="button"
              size="sm"
              variant="outline"
              disabled={page <= 1}
              onClick={() => setPage(page - 1)}
              className="h-7 text-xs"
            >
              Previous
            </Button>
            <Button
              type="button"
              size="sm"
              variant="outline"
              disabled={page >= meta.last_page}
              onClick={() => setPage(page + 1)}
              className="h-7 text-xs"
            >
              Next
            </Button>
          </div>
        </div>
      )}
    </div>
  );
}

// ==========================================
// 5. DETAIL SETTINGS TAB
// ==========================================
function DetailSettingsTab({
  businessId,
  data,
  accountLimitQuery,
  onUpdateSuccess,
}: {
  businessId: string;
  data: BusinessDetailResponse;
  accountLimitQuery: {
    data?: CommercialAccountLimitPayload;
    isLoading: boolean;
    isError: boolean;
    refetch: () => void;
  };
  onUpdateSuccess: () => void;
}) {
  const { billing_status, current_pricing_version, pricing_versions } = data;
  const currentPricing = current_pricing_version ?? null;

  // Check if a future / scheduled version exists
  const scheduledVersion = useMemo(() => {
    return pricing_versions.find((v) => new Date(v.effective_from).getTime() > Date.now()) || null;
  }, [pricing_versions]);

  // Status Change Dialog
  const [statusDialogOpen, setStatusDialogOpen] = useState(false);
  const [statusReason, setStatusReason] = useState('');
  const statusMutation = useMutation({
    mutationFn: () => {
      const nextStatus = billing_status === 'active' ? 'paused' : 'active';
      return commercialBillingAdminApi.updateStatus(businessId, nextStatus, statusReason.trim());
    },
    onSuccess: () => {
      toast.success('Billing status updated successfully');
      setStatusDialogOpen(false);
      setStatusReason('');
      onUpdateSuccess();
    },
    onError: (err: Error) => {
      toast.error(err.message || 'Failed to update billing status');
    },
  });

  // Rate Change Dialog
  const [rateDialogOpen, setRateDialogOpen] = useState(false);
  const [feeRatePercent, setFeeRatePercent] = useState('');
  const [effectiveFrom, setEffectiveFrom] = useState('');
  const [rateReason, setRateReason] = useState('');
  const [rateError, setRateError] = useState<string | null>(null);

  // Initial policy form states (explicitly collected when no pricing exists)
  const [billableSources, setBillableSources] = useState<string[]>([]);
  const [valueComponentsOption, setValueComponentsOption] = useState<'' | 'items' | 'items_delivery' | 'total'>('');
  const [discountTreatment, setDiscountTreatment] = useState<'' | 'after_discount' | 'before_discount'>('');
  const [minFeeInput, setMinFeeInput] = useState('');
  const [maxFeeInput, setMaxFeeInput] = useState('');

  const openRateDialog = () => {
    setFeeRatePercent(currentPricing ? (currentPricing.rate_basis_points / 100).toString() : '');
    setEffectiveFrom(new Date().toISOString().slice(0, 16));
    setRateReason('');
    setRateError(null);
    if (!currentPricing) {
      setBillableSources([]);
      setValueComponentsOption('');
      setDiscountTreatment('');
      setMinFeeInput('');
      setMaxFeeInput('');
    }
    setRateDialogOpen(true);
  };

  const rateMutation = useMutation({
    mutationFn: async () => {
      const basisPoints = percentToBasisPoints(feeRatePercent);
      if (basisPoints === null) {
        throw new Error('Rate must be a valid percentage between 0 and 100 with at most 2 decimal places.');
      }

      if (currentPricing) {
        if (!rateReason.trim()) {
          throw new Error('Reason is required when superseding fee rate.');
        }
        if (scheduledVersion) {
          throw new Error('A future scheduled version already exists. Remove or wait for the scheduled version before superseding.');
        }
        return commercialBillingAdminApi.supersedePricing(businessId, {
          rate_basis_points: basisPoints,
          effective_from: new Date(effectiveFrom).toISOString(),
          reason: rateReason.trim(),
          currency: currentPricing.currency || data.business.currency || 'PKR',
          billable_sources: currentPricing.billable_sources,
          eligible_value_components: currentPricing.eligible_value_components,
          discount_treatment: currentPricing.discount_treatment,
          minimum_fee_minor: currentPricing.minimum_fee_minor ?? null,
          maximum_fee_minor: currentPricing.maximum_fee_minor ?? null,
          charge_trigger: currentPricing.charge_trigger || 'completed',
          billing_cycle: currentPricing.billing_cycle || 'per_order',
          billing_model: currentPricing.billing_model || 'percentage',
        });
      } else {
        if (scheduledVersion) {
          throw new Error('A future scheduled version already exists. Remove or wait for the scheduled version before setting pricing.');
        }
        if (billableSources.length === 0) {
          throw new Error('Please select at least one billable order source.');
        }
        if (!valueComponentsOption) {
          throw new Error('Please select eligible value components.');
        }
        if (!discountTreatment) {
          throw new Error('Please select discount treatment.');
        }
        let eligibleComponents: string[] = [];
        if (valueComponentsOption === 'items') {
          eligibleComponents = ['items'];
        } else if (valueComponentsOption === 'items_delivery') {
          eligibleComponents = ['items', 'delivery'];
        } else if (valueComponentsOption === 'total') {
          eligibleComponents = ['total'];
        }

        let minFeeMinor: number | null = null;
        if (minFeeInput.trim()) {
          minFeeMinor = parseDecimalToMinor(minFeeInput);
          if (minFeeMinor === null) {
            throw new Error('Minimum fee must be a valid non-negative amount with at most 2 decimal places.');
          }
        }

        let maxFeeMinor: number | null = null;
        if (maxFeeInput.trim()) {
          maxFeeMinor = parseDecimalToMinor(maxFeeInput);
          if (maxFeeMinor === null) {
            throw new Error('Maximum fee must be a valid non-negative amount with at most 2 decimal places.');
          }
        }

        if (minFeeMinor !== null && maxFeeMinor !== null && maxFeeMinor < minFeeMinor) {
          throw new Error('Maximum fee cannot be less than minimum fee.');
        }

        return commercialBillingAdminApi.createPricing(businessId, {
          rate_basis_points: basisPoints,
          effective_from: new Date(effectiveFrom).toISOString(),
          currency: data.business.currency || 'PKR',
          billable_sources: billableSources,
          eligible_value_components: eligibleComponents,
          discount_treatment: discountTreatment,
          minimum_fee_minor: minFeeMinor,
          maximum_fee_minor: maxFeeMinor,
          charge_trigger: 'completed',
          billing_cycle: 'per_order',
          billing_model: 'percentage',
        });
      }
    },
    onSuccess: () => {
      toast.success(currentPricing ? 'Fee rate superseded with new version' : 'Fee rate created successfully');
      setRateDialogOpen(false);
      onUpdateSuccess();
    },
    onError: (err: Error) => {
      setRateError(err.message || 'Failed to update fee rate.');
    },
  });

  return (
    <div className="space-y-6">
      {/* 0. Scheduled Version Notice if present */}
      {scheduledVersion && (
        <div className="rounded-xl border border-blue-200 bg-blue-50/70 p-4 text-xs text-blue-900 flex items-start gap-3">
          <Clock className="h-5 w-5 text-blue-600 shrink-0 mt-0.5" />
          <div>
            <p className="font-semibold">Future Scheduled Pricing Active</p>
            <p className="mt-0.5 text-blue-700">
              Version v{scheduledVersion.version} ({scheduledVersion.percent}) is scheduled to take effect on{' '}
              {new Date(scheduledVersion.effective_from).toLocaleString()}. Additional fee changes cannot be created or superseded from this surface until the scheduled version becomes active or is otherwise rescheduled/removed by supported workflow.
            </p>
          </div>
        </div>
      )}

      {/* 1. Billing Status Section */}
      <div className="rounded-xl border border-slate-200 bg-white p-5">
        <div className="flex items-center justify-between">
          <div>
            <h4 className="text-sm font-semibold text-slate-900">Billing Status</h4>
            <p className="text-xs text-slate-500">Control commercial charging and statement generation for this restaurant.</p>
          </div>
          <div className="flex items-center gap-3">
            <Badge
              variant={billing_status === 'active' ? 'outline' : 'secondary'}
              className={billing_status === 'active' ? 'border-emerald-300 bg-emerald-50 text-emerald-700' : 'bg-slate-100 text-slate-600'}
            >
              {billing_status === 'active' ? 'Active' : 'Paused'}
            </Badge>
            <Button
              type="button"
              size="sm"
              variant="outline"
              onClick={() => setStatusDialogOpen(true)}
              className="text-xs"
            >
              {billing_status === 'active' ? 'Pause Billing' : 'Activate Billing'}
            </Button>
          </div>
        </div>
      </div>

      {/* 2. Fee Rate Management Section */}
      <div className="rounded-xl border border-slate-200 bg-white p-5">
        <div className="flex items-center justify-between border-b border-slate-100 pb-4">
          <div>
            <h4 className="text-sm font-semibold text-slate-900">Fee Rate</h4>
            <p className="text-xs text-slate-500">OrderPilot commission percentage on billable completed orders.</p>
          </div>
          <Button
            type="button"
            size="sm"
            onClick={openRateDialog}
            disabled={Boolean(scheduledVersion)}
            title={scheduledVersion ? 'A future pricing version is already scheduled' : undefined}
            className="text-xs font-medium"
          >
            {currentPricing ? 'Change Fee Rate' : 'Set Fee Rate'}
          </Button>
        </div>

        <div className="mt-4 grid grid-cols-2 gap-4 text-xs">
          <div className="rounded-lg bg-slate-50 p-3">
            <span className="text-slate-500 uppercase tracking-wider font-medium">Current Rate</span>
            <div className="mt-1 text-lg font-bold text-slate-900">
              {currentPricing ? currentPricing.percent : 'Not configured'}
            </div>
          </div>
          <div className="rounded-lg bg-slate-50 p-3">
            <span className="text-slate-500 uppercase tracking-wider font-medium">Active Version</span>
            <div className="mt-1 text-lg font-bold text-slate-900">
              {currentPricing ? `v${currentPricing.version}` : 'None'}
            </div>
          </div>
        </div>
      </div>

      {/* 3. Fee Rate History (Pricing Versions) */}
      <div className="rounded-xl border border-slate-200 bg-white p-5">
        <h4 className="text-sm font-semibold text-slate-900">Fee Rate History</h4>
        <p className="text-xs text-slate-500 mb-4">Historical audit record of all pricing policies applied to this restaurant.</p>

        <div className="overflow-x-auto rounded-lg border border-slate-200">
          <table className="w-full text-left text-xs">
            <thead className="bg-slate-50 text-slate-500 font-semibold border-b border-slate-200">
              <tr>
                <th className="p-2.5">Version</th>
                <th className="p-2.5">Fee Rate</th>
                <th className="p-2.5">Effective From</th>
                <th className="p-2.5">Effective Until</th>
                <th className="p-2.5">Status</th>
              </tr>
            </thead>
            <tbody className="divide-y divide-slate-100">
              {pricing_versions.length === 0 ? (
                <tr>
                  <td colSpan={5} className="p-4 text-center text-slate-500">No pricing versions recorded.</td>
                </tr>
              ) : (
                pricing_versions.map((ver) => {
                  const isCurrent = currentPricing?.id === ver.id;
                  const isScheduled = !isCurrent && new Date(ver.effective_from).getTime() > Date.now();
                  return (
                    <tr key={ver.id} className="hover:bg-slate-50/80">
                      <td className="p-2.5 font-bold text-slate-900">v{ver.version}</td>
                      <td className="p-2.5 font-semibold text-emerald-700">{ver.percent}</td>
                      <td className="p-2.5 text-slate-600">{new Date(ver.effective_from).toLocaleDateString()}</td>
                      <td className="p-2.5 text-slate-600">
                        {ver.effective_until ? new Date(ver.effective_until).toLocaleDateString() : isScheduled ? 'Until superseded' : 'Present (Current)'}
                      </td>
                      <td className="p-2.5">
                        {isCurrent ? (
                          <Badge variant="outline" className="border-emerald-300 bg-emerald-50 text-emerald-700 text-[10px]">
                            Current
                          </Badge>
                        ) : isScheduled ? (
                          <Badge variant="outline" className="border-blue-300 bg-blue-50 text-blue-700 text-[10px]">
                            Scheduled
                          </Badge>
                        ) : (
                          <Badge variant="outline" className="border-slate-200 bg-slate-100 text-slate-600 text-[10px]">
                            Historical
                          </Badge>
                        )}
                      </td>
                    </tr>
                  );
                })
              )}
            </tbody>
          </table>
        </div>
      </div>

      {/* 4. Account Limit & Collection Protection Section */}
      <AccountProtectionSettingsSection
        businessId={businessId}
        businessCurrency={data.business?.currency || 'PKR'}
        payload={accountLimitQuery.data}
        isLoading={accountLimitQuery.isLoading}
        isError={accountLimitQuery.isError}
        onRetry={() => accountLimitQuery.refetch()}
        onUpdated={() => {
          accountLimitQuery.refetch();
          onUpdateSuccess();
        }}
      />

      {/* Dialog: Billing Status Change */}
      <Dialog open={statusDialogOpen} onOpenChange={setStatusDialogOpen}>
        <DialogContent className="max-w-md">
          <DialogHeader>
            <DialogTitle>
              {billing_status === 'active' ? 'Pause Commercial Billing' : 'Activate Commercial Billing'}
            </DialogTitle>
            <DialogDescription>
              {billing_status === 'active'
                ? 'Pausing stops automatic commercial statement billing for this restaurant. Orders will remain recorded.'
                : 'Activating resumes normal weekly statement finalization and commercial invoicing.'}
            </DialogDescription>
          </DialogHeader>

          <div className="space-y-3 py-2">
            <label className="text-xs font-semibold text-slate-700">
              Reason for status change <span className="text-rose-500">*</span>
              <Input
                value={statusReason}
                onChange={(e) => setStatusReason(e.target.value)}
                placeholder="Operational reason for audit log..."
                className="mt-1 text-xs"
              />
            </label>
          </div>

          <DialogFooter>
            <Button variant="outline" size="sm" onClick={() => setStatusDialogOpen(false)}>
              Cancel
            </Button>
            <Button
              size="sm"
              disabled={!statusReason.trim() || statusMutation.isPending}
              onClick={() => statusMutation.mutate()}
            >
              {statusMutation.isPending && <Loader2 className="mr-2 h-3.5 w-3.5 animate-spin" />}
              Confirm Change
            </Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>

      {/* Dialog: Fee Rate Change / Supersede */}
      <Dialog open={rateDialogOpen} onOpenChange={setRateDialogOpen}>
        <DialogContent className="max-w-md max-h-[90vh] overflow-y-auto">
          <DialogHeader>
            <DialogTitle>
              {currentPricing ? 'Change Fee Rate' : 'Set Fee Rate'}
            </DialogTitle>
            <DialogDescription>
              Existing orders keep their historical rate. The new rate applies according to the selected effective date.
            </DialogDescription>
          </DialogHeader>

          <div className="space-y-4 py-2 text-xs">
            <div className="rounded-lg bg-blue-50/70 border border-blue-100 p-3 text-blue-900">
              <p className="font-semibold">Immutable Historical Policy</p>
              <p className="mt-0.5 text-[11px] text-blue-700">
                A new version will be created. Historical bills and closed statements remain protected and frozen.
              </p>
            </div>

            <div>
              <label className="font-semibold text-slate-700">
                Fee Rate Percentage (%) <span className="text-rose-500">*</span>
              </label>
              <div className="relative mt-1">
                <Input
                  type="text"
                  inputMode="decimal"
                  value={feeRatePercent}
                  onChange={(e) => {
                    setFeeRatePercent(e.target.value);
                    if (rateError) setRateError(null);
                  }}
                  placeholder="e.g. 10 or 2.75"
                  className="pr-8 text-xs font-semibold"
                />
                <span className="absolute right-3 top-2.5 text-slate-400 font-bold">%</span>
              </div>
              <p className="mt-1 text-[11px] text-slate-500">
                {feeRatePercent.trim() !== ''
                  ? percentToBasisPoints(feeRatePercent) !== null
                    ? `Equivalent to ${percentToBasisPoints(feeRatePercent)} basis points.`
                    : 'Invalid percentage. Use standard decimal format (max 2 decimal places, 0-100).'
                  : 'Enter a fee percentage.'}
              </p>
            </div>

            <div>
              <label className="font-semibold text-slate-700">
                Effective From Date <span className="text-rose-500">*</span>
              </label>
              <Input
                type="datetime-local"
                value={effectiveFrom}
                onChange={(e) => setEffectiveFrom(e.target.value)}
                className="mt-1 text-xs"
              />
            </div>

            {/* When superseding: Preserved configuration display */}
            {currentPricing && (
              <div className="rounded-lg bg-slate-50 border border-slate-200 p-3 space-y-1 text-[11px] text-slate-600">
                <p className="font-semibold text-slate-800 mb-1">Preserved Pricing Policy</p>
                <p>Sources: <span className="font-medium text-slate-900">{currentPricing.billable_sources?.join(', ') || 'web'}</span></p>
                <p>Components: <span className="font-medium text-slate-900">{currentPricing.eligible_value_components?.join(', ') || 'items'}</span></p>
                <p>Discount: <span className="font-medium text-slate-900">{currentPricing.discount_treatment || 'after_discount'}</span></p>
                <p>Currency: <span className="font-medium text-slate-900">{currentPricing.currency}</span></p>
              </div>
            )}

            {currentPricing && (
              <div>
                <label className="font-semibold text-slate-700">
                  Reason for rate change <span className="text-rose-500">*</span>
                </label>
                <Input
                  value={rateReason}
                  onChange={(e) => setRateReason(e.target.value)}
                  placeholder="e.g. Renegotiated contract tier..."
                  className="mt-1 text-xs"
                />
              </div>
            )}

            {/* When creating initial pricing: Explicit policy configuration */}
            {!currentPricing && (
              <div className="space-y-4 rounded-lg border border-slate-200 bg-slate-50/50 p-3">
                <p className="font-semibold text-slate-800">Commercial Policy Configuration</p>
                <p className="text-[11px] text-slate-500">
                  Configure billing rules for this restaurant. Defaults are not assumed.
                </p>

                {/* Billable Sources */}
                <div>
                  <label className="font-semibold text-slate-700 block mb-1.5">
                    Billable Order Sources <span className="text-rose-500">*</span>
                  </label>
                  <div className="space-y-1.5">
                    {[
                      { id: 'web', label: 'Web Storefront (web)' },
                      { id: 'whatsapp_ai', label: 'WhatsApp AI (whatsapp_ai)' },
                      { id: 'table_qr', label: 'Table QR (table_qr)' },
                    ].map((src) => (
                      <label key={src.id} className="flex items-center gap-2 cursor-pointer text-slate-700">
                        <input
                          type="checkbox"
                          checked={billableSources.includes(src.id)}
                          onChange={(e) => {
                            if (e.target.checked) {
                              setBillableSources([...billableSources, src.id]);
                            } else {
                              setBillableSources(billableSources.filter((s) => s !== src.id));
                            }
                          }}
                          className="h-3.5 w-3.5 rounded border-slate-300 text-indigo-600 focus:ring-indigo-500"
                        />
                        <span>{src.label}</span>
                      </label>
                    ))}
                  </div>
                </div>

                {/* Eligible Value Components */}
                <div>
                  <label className="font-semibold text-slate-700 block mb-1.5">
                    Eligible Value Components <span className="text-rose-500">*</span>
                  </label>
                  <select
                    aria-label="Eligible Value Components"
                    value={valueComponentsOption}
                    onChange={(e) => setValueComponentsOption(e.target.value as '' | 'items' | 'items_delivery' | 'total')}
                    className="w-full h-8 rounded-md border border-slate-300 bg-white px-2.5 text-xs text-slate-800"
                  >
                    <option value="" disabled>Select value components…</option>
                    <option value="items_delivery">Items & Delivery (items, delivery)</option>
                    <option value="items">Items Only (items)</option>
                    <option value="total">Total Order Value (total)</option>
                  </select>
                </div>

                {/* Discount Treatment */}
                <div>
                  <label className="font-semibold text-slate-700 block mb-1.5">
                    Discount Treatment <span className="text-rose-500">*</span>
                  </label>
                  <select
                    aria-label="Discount Treatment"
                    value={discountTreatment}
                    onChange={(e) => setDiscountTreatment(e.target.value as '' | 'after_discount' | 'before_discount')}
                    className="w-full h-8 rounded-md border border-slate-300 bg-white px-2.5 text-xs text-slate-800"
                  >
                    <option value="" disabled>Select discount treatment…</option>
                    <option value="after_discount">After Discount (Commission on net discounted order value)</option>
                    <option value="before_discount">Before Discount (Commission on gross pre-discount value)</option>
                  </select>
                </div>

                {/* Min / Max Fee Bounds */}
                <div className="grid grid-cols-2 gap-3">
                  <div>
                    <label className="font-semibold text-slate-700 block mb-1">
                      Min Fee ({data.business.currency || 'PKR'}) (Optional)
                    </label>
                    <Input
                      type="text"
                      inputMode="decimal"
                      value={minFeeInput}
                      onChange={(e) => setMinFeeInput(e.target.value)}
                      placeholder="e.g. 10.00"
                      className="h-8 text-xs"
                    />
                  </div>
                  <div>
                    <label className="font-semibold text-slate-700 block mb-1">
                      Max Fee ({data.business.currency || 'PKR'}) (Optional)
                    </label>
                    <Input
                      type="text"
                      inputMode="decimal"
                      value={maxFeeInput}
                      onChange={(e) => setMaxFeeInput(e.target.value)}
                      placeholder="e.g. 500.00"
                      className="h-8 text-xs"
                    />
                  </div>
                </div>

                {/* Read-Only System Fixed Policies */}
                <div className="grid grid-cols-2 gap-2 text-[11px] text-slate-500 bg-white border border-slate-200 rounded p-2.5">
                  <div><span className="font-medium text-slate-700">Currency:</span> {data.business.currency || 'PKR'}</div>
                  <div><span className="font-medium text-slate-700">Model:</span> Percentage</div>
                  <div><span className="font-medium text-slate-700">Cycle:</span> Per Order</div>
                  <div><span className="font-medium text-slate-700">Trigger:</span> Completed Orders Only</div>
                </div>
              </div>
            )}

            {rateError && (
              <div className="rounded-md bg-rose-50 border border-rose-200 p-2 text-rose-700 text-xs">
                {rateError}
              </div>
            )}
          </div>

          <DialogFooter>
            <Button variant="outline" size="sm" onClick={() => setRateDialogOpen(false)}>
              Cancel
            </Button>
            <Button
              size="sm"
              disabled={
                percentToBasisPoints(feeRatePercent) === null ||
                Boolean(scheduledVersion) ||
                (currentPricing ? !rateReason.trim() : (billableSources.length === 0 || !valueComponentsOption || !discountTreatment)) ||
                rateMutation.isPending
              }
              onClick={() => rateMutation.mutate()}
            >
              {rateMutation.isPending && <Loader2 className="mr-2 h-3.5 w-3.5 animate-spin" />}
              {currentPricing ? 'Supersede Rate' : 'Save Rate'}
            </Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>
    </div>
  );
}
