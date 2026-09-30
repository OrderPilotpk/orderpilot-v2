import React, { useState, useEffect } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import {
  FileText,
  History,
  Receipt,
  WalletCards,
  Plus,
  RefreshCw,
  Search,
  AlertCircle,
  CheckCircle2,
  XCircle,
  X,
  ArrowUpRight,
  Clock,
  CircleDollarSign,
  Landmark,
  Eye,
  Sliders,
} from 'lucide-react';
import { toast } from 'sonner';
import {
  commercialBillingAdminApi,
  type OrderFilters,
  type Statement,
  type PricingVersion,
  type OrderEntry,
  type OrderDetail,
  type CommercialAuditLog,
} from '../api/commercialBillingAdminApi';
import { AiStatusBadge } from '../ai/AiUsageUi';
import { CommercialOrderDrawer } from './CommercialOrderDrawer';
import { Button } from '../../../components/ui/button';
import { Badge } from '../../../components/ui/badge';
import { Skeleton } from '../../../components/ui/skeleton';
import {
  Dialog,
  DialogContent,
  DialogHeader,
  DialogTitle,
  DialogDescription,
  DialogFooter,
} from '../../../components/ui/dialog';

type Section = 'summary' | 'orders' | 'statements' | 'activity';

const SOURCES = ['whatsapp_ai', 'web', 'table_qr', 'manual', 'admin'];

const REASON_LABELS: Record<string, string> = {
  data_inconsistent: 'Financial snapshot requires review',
  test_order: 'Test order',
  manual_source: 'Manual order is excluded by pricing policy',
  admin_source: 'Admin order is excluded by pricing policy',
  unsupported_source: 'Source is not billable',
  missing_pricing: 'Pricing was not configured',
  charge_trigger_not_reached: 'Order is not completed',
};

export function BusinessCommercialBillingPanel({ businessId }: { businessId: string }) {
  const queryClient = useQueryClient();
  const [section, setSection] = useState<Section>('summary');

  // Filters
  const [orderSearch, setOrderSearch] = useState('');
  const [debouncedOrderSearch, setDebouncedOrderSearch] = useState('');
  const [orderSource, setOrderSource] = useState('');
  const [orderBillingStatus, setOrderBillingStatus] = useState('');
  const [orderPricingVersion, setOrderPricingVersion] = useState('');
  const [orderPage, setOrderPage] = useState(1);

  const [statementSearch, setStatementSearch] = useState('');
  const [debouncedStatementSearch, setDebouncedStatementSearch] = useState('');
  const [statementStatus, setStatementStatus] = useState('');
  const [statementCollectionStatus, setStatementCollectionStatus] = useState('');
  const [statementPage, setStatementPage] = useState(1);

  // Selected drawers
  const [selectedOrderId, setSelectedOrderId] = useState<string | null>(null);
  const [selectedStatementId, setSelectedStatementId] = useState<string | null>(null);

  useEffect(() => {
    const timer = setTimeout(() => {
      setDebouncedOrderSearch(orderSearch);
      setOrderPage(1);
    }, 400);
    return () => clearTimeout(timer);
  }, [orderSearch]);

  useEffect(() => {
    const timer = setTimeout(() => {
      setDebouncedStatementSearch(statementSearch);
      setStatementPage(1);
    }, 400);
    return () => clearTimeout(timer);
  }, [statementSearch]);

  // Queries
  const detailQuery = useQuery({
    queryKey: ['admin-commercial-business', businessId],
    queryFn: () => commercialBillingAdminApi.business(businessId),
  });

  const ordersQuery = useQuery({
    queryKey: [
      'admin-commercial-orders',
      businessId,
      orderPage,
      debouncedOrderSearch,
      orderSource,
      orderBillingStatus,
      orderPricingVersion,
    ],
    queryFn: () =>
      commercialBillingAdminApi.orders(businessId, {
        page: orderPage,
        search: debouncedOrderSearch || undefined,
        source: orderSource || undefined,
        billing_status: orderBillingStatus || undefined,
        pricing_version_id: orderPricingVersion || undefined,
      }),
  });

  const statementsQuery = useQuery({
    queryKey: [
      'admin-commercial-statements',
      businessId,
      statementPage,
      debouncedStatementSearch,
      statementStatus,
      statementCollectionStatus,
    ],
    queryFn: () =>
      commercialBillingAdminApi.statements(businessId, {
        page: statementPage,
        search: debouncedStatementSearch || undefined,
        status: statementStatus || undefined,
        collection_status: statementCollectionStatus || undefined,
      }),
  });

  const auditQuery = useQuery({
    queryKey: ['admin-commercial-audit', businessId],
    queryFn: () => commercialBillingAdminApi.audit(businessId),
  });

  const singleOrderQuery = useQuery({
    queryKey: ['admin-commercial-order', businessId, selectedOrderId],
    queryFn: () => commercialBillingAdminApi.order(businessId, selectedOrderId!),
    enabled: Boolean(selectedOrderId),
  });

  const singleStatementQuery = useQuery({
    queryKey: ['admin-commercial-statement', businessId, selectedStatementId],
    queryFn: () => commercialBillingAdminApi.statement(businessId, selectedStatementId!),
    enabled: Boolean(selectedStatementId),
  });

  const refreshAll = () => {
    queryClient.invalidateQueries({ queryKey: ['admin-commercial-business', businessId] });
    queryClient.invalidateQueries({ queryKey: ['admin-commercial-orders', businessId] });
    queryClient.invalidateQueries({ queryKey: ['admin-commercial-statements', businessId] });
    queryClient.invalidateQueries({ queryKey: ['admin-commercial-audit', businessId] });
    queryClient.invalidateQueries({ queryKey: ['admin-commercial-overview'] });
    queryClient.invalidateQueries({ queryKey: ['admin-commercial-businesses'] });
    if (selectedStatementId) {
      queryClient.invalidateQueries({ queryKey: ['admin-commercial-statement', businessId, selectedStatementId] });
    }
  };

  if (detailQuery.isLoading) {
    return (
      <div className="space-y-4">
        <Skeleton className="h-28 rounded-2xl" />
        <Skeleton className="h-72 rounded-2xl" />
      </div>
    );
  }

  if (detailQuery.isError || !detailQuery.data) {
    return (
      <div className="rounded-2xl border border-rose-200 bg-rose-50/60 p-8 text-center">
        <AlertCircle className="mx-auto h-7 w-7 text-rose-600" />
        <h3 className="mt-2 text-sm font-bold text-rose-800">Commercial billing details unavailable</h3>
        <p className="mt-1 text-xs text-rose-600">Please verify network connection and retry.</p>
        <Button
          type="button"
          variant="outline"
          size="sm"
          onClick={() => detailQuery.refetch()}
          className="mt-3 rounded-xl border-rose-300 text-rose-700 text-xs"
        >
          <RefreshCw className="mr-1.5 h-3.5 w-3.5" /> Retry
        </Button>
      </div>
    );
  }

  const data = detailQuery.data;
  const currentPricing =
    data.pricing_versions.find((v) => !v.effective_until) ?? data.pricing_versions[0];

  const tabs = [
    { key: 'summary', label: 'Summary', icon: WalletCards },
    { key: 'orders', label: 'Orders', icon: Receipt },
    { key: 'statements', label: 'Statements', icon: FileText },
    { key: 'activity', label: 'Activity', icon: History },
  ] as const;

  return (
    <div className="space-y-6">
      {/* Header */}
      <header className="flex flex-wrap items-center justify-between gap-4 border-b border-slate-100 pb-4">
        <div>
          <p className="text-xs font-bold uppercase tracking-wider text-[#16A34A]">
            Business 360 · Commercial Ledger
          </p>
          <h2 className="mt-1 text-xl font-bold tracking-tight text-slate-900">
            Commercial Billing — {data.business.name}
          </h2>
          <p className="mt-1 text-xs text-slate-500">
            Authoritative order billing ledger, pricing contracts, statements, and payment collections.
          </p>
        </div>
        <div className="flex items-center gap-3">
          <AiStatusBadge status={data.billing_status} />
          <Button
            type="button"
            variant="outline"
            size="sm"
            onClick={refreshAll}
            className="rounded-xl text-xs font-semibold h-8.5"
          >
            <RefreshCw className="mr-1.5 h-3.5 w-3.5" /> Refresh
          </Button>
        </div>
      </header>

      {/* Navigation Sub-Tabs */}
      <nav className="flex gap-1 overflow-x-auto rounded-xl border border-slate-200/80 bg-white p-1 shadow-xs">
        {tabs.map(({ key, label, icon: Icon }) => (
          <button
            key={key}
            type="button"
            onClick={() => setSection(key)}
            className={`inline-flex items-center gap-2 rounded-lg px-4 py-2 text-xs font-semibold transition-colors ${
              section === key
                ? 'bg-[#16A34A] text-white shadow-xs'
                : 'text-slate-500 hover:bg-slate-50 hover:text-slate-900'
            }`}
          >
            <Icon className="h-4 w-4" />
            {label}
          </button>
        ))}
      </nav>

      {/* Sections */}
      {section === 'summary' && (
        <SummarySection
          businessId={businessId}
          data={data}
          currentPricing={currentPricing}
          onRefresh={refreshAll}
        />
      )}

      {section === 'orders' && (
        <OrdersSection
          query={ordersQuery}
          search={orderSearch}
          setSearch={setOrderSearch}
          source={orderSource}
          setSource={setOrderSource}
          billingStatus={orderBillingStatus}
          setBillingStatus={setOrderBillingStatus}
          pricingVersion={orderPricingVersion}
          setPricingVersion={setOrderPricingVersion}
          versions={data.pricing_versions}
          page={orderPage}
          setPage={setOrderPage}
          onSelectOrder={setSelectedOrderId}
        />
      )}

      {section === 'statements' && (
        <StatementsSection
          businessId={businessId}
          query={statementsQuery}
          search={statementSearch}
          setSearch={setStatementSearch}
          status={statementStatus}
          setStatus={setStatementStatus}
          collectionStatus={statementCollectionStatus}
          setCollectionStatus={setStatementCollectionStatus}
          page={statementPage}
          setPage={setStatementPage}
          onSelectStatement={setSelectedStatementId}
          onRefresh={refreshAll}
        />
      )}

      {section === 'activity' && <ActivitySection query={auditQuery} />}

      {/* Order Detail Drawer */}
      {selectedOrderId && singleOrderQuery.data && (
        <CommercialOrderDrawer
          order={singleOrderQuery.data}
          onClose={() => setSelectedOrderId(null)}
        />
      )}

      {/* Statement Detail Drawer */}
      {selectedStatementId && singleStatementQuery.data && (
        <StatementDetailModal
          businessId={businessId}
          statement={singleStatementQuery.data}
          onClose={() => setSelectedStatementId(null)}
          onRefresh={refreshAll}
        />
      )}
    </div>
  );
}

// ----------------------------------------------------------------------
// 1. Summary Section Component
// ----------------------------------------------------------------------

function SummarySection({
  businessId,
  data,
  currentPricing,
  onRefresh,
}: {
  businessId: string;
  data: {
    business: { id: string; name: string; slug: string };
    billing_status: string;
    overview: Record<string, unknown>;
    pricing_versions: PricingVersion[];
  };
  currentPricing?: PricingVersion;
  onRefresh: () => void;
}) {
  const [showPricingModal, setShowPricingModal] = useState(false);
  const [pauseReason, setPauseReason] = useState('');
  const [showPauseConfirm, setShowPauseConfirm] = useState(false);

  const statusMutation = useMutation({
    mutationFn: (nextStatus: 'active' | 'paused') =>
      commercialBillingAdminApi.updateStatus(businessId, nextStatus, pauseReason || `Billing ${nextStatus}`),
    onSuccess: () => {
      toast.success(`Commercial billing ${data.billing_status === 'active' ? 'paused' : 'resumed'}`);
      setShowPauseConfirm(false);
      setPauseReason('');
      onRefresh();
    },
    onError: (err: Error) => toast.error(err.message),
  });

  const overview = data.overview as {
    current_fee_rate?: { percent?: string; effective_from?: string; basis_points?: number };
    period?: { label?: string };
    orders_handled?: number;
    eligible_order_value?: { formatted: string };
    estimated_charges?: { formatted: string };
  };

  const summaryCards = [
    {
      label: 'Current Pricing Rate',
      value: overview.current_fee_rate?.percent ?? (currentPricing ? currentPricing.percent : 'Not configured'),
      helper: overview.current_fee_rate?.effective_from
        ? `Since ${new Date(overview.current_fee_rate.effective_from).toLocaleDateString()}`
        : 'Contract active',
      icon: CircleDollarSign,
    },
    {
      label: 'Pricing Base',
      value: currentPricing
        ? currentPricing.eligible_value_components.join(' + ').toUpperCase()
        : 'Not configured',
      helper: currentPricing ? `${currentPricing.discount_treatment.replace(/_/g, ' ')}` : 'N/A',
      icon: Sliders,
    },
    {
      label: 'Orders Handled',
      value: String(overview.orders_handled ?? 0),
      helper: 'In current cycle',
      icon: Receipt,
    },
    {
      label: 'Eligible Order Value',
      value: overview.eligible_order_value?.formatted ?? 'Rs. 0',
      helper: 'Gross charging base',
      icon: WalletCards,
    },
    {
      label: 'Estimated Accrued Fee',
      value: overview.estimated_charges?.formatted ?? 'Rs. 0',
      helper: 'Unfinalized order fee accrual',
      icon: Landmark,
    },
    {
      label: 'Commercial Status',
      value: data.billing_status.toUpperCase(),
      helper: data.billing_status === 'active' ? 'Evaluating completed orders' : 'Billing paused',
      icon: CheckCircle2,
      alert: data.billing_status === 'paused',
    },
  ];

  return (
    <div className="space-y-6">
      {/* Current Pricing & Overview Cards */}
      <section className="rounded-2xl border border-slate-200/80 bg-white p-6 shadow-xs">
        <div className="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between border-b border-slate-100 pb-4">
          <div>
            <h3 className="text-sm font-bold text-slate-900">Current Commercial Terms</h3>
            <p className="text-xs text-slate-500">
              Active pricing version applied to incoming completed restaurant orders.
            </p>
          </div>
          <div className="flex items-center gap-2">
            <Button
              type="button"
              onClick={() => setShowPricingModal(true)}
              className="bg-[#16A34A] hover:bg-[#15803D] text-white text-xs font-semibold rounded-xl h-9 px-4"
            >
              <Plus className="mr-1.5 h-3.5 w-3.5" /> Change Pricing
            </Button>
            <Button
              type="button"
              variant="outline"
              size="sm"
              onClick={() => setShowPauseConfirm(true)}
              className={`rounded-xl text-xs font-semibold h-9 px-3.5 ${
                data.billing_status === 'active'
                  ? 'border-amber-300 text-amber-700 hover:bg-amber-50'
                  : 'border-emerald-300 text-emerald-700 hover:bg-emerald-50'
              }`}
            >
              {data.billing_status === 'active' ? 'Pause Billing' : 'Resume Billing'}
            </Button>
          </div>
        </div>

        <div className="mt-5 grid grid-cols-2 gap-3.5 sm:grid-cols-3 xl:grid-cols-6">
          {summaryCards.map((c) => (
            <div
              key={c.label}
              className={`rounded-xl border p-3.5 shadow-2xs ${
                c.alert ? 'border-amber-300 bg-amber-50/30' : 'border-slate-200/80 bg-slate-50/40'
              }`}
            >
              <c.icon className="h-4 w-4 text-[#16A34A]" />
              <div className="mt-2 text-[10px] font-semibold uppercase text-slate-500">{c.label}</div>
              <div className="mt-1 text-base font-bold tracking-tight text-slate-900">{c.value}</div>
              <div className="mt-1 text-[11px] text-slate-400">{c.helper}</div>
            </div>
          ))}
        </div>
      </section>

      {/* Pricing Version History */}
      <section className="overflow-hidden rounded-2xl border border-slate-200/80 bg-white shadow-xs">
        <div className="border-b border-slate-100 p-5">
          <h3 className="text-sm font-bold text-slate-900">Pricing Version History</h3>
          <p className="text-xs text-slate-500">
            Immutable version log. When pricing is updated, previous historical charges remain untouched.
          </p>
        </div>

        <div className="overflow-x-auto">
          <table className="w-full min-w-[700px] text-left text-xs">
            <thead className="border-b border-slate-100 bg-slate-50/75 text-[10px] uppercase font-bold text-slate-500 tracking-wider">
              <tr>
                <th className="px-4 py-3">Version</th>
                <th className="px-4 py-3">Effective From</th>
                <th className="px-4 py-3">Effective Until</th>
                <th className="px-4 py-3">Rate</th>
                <th className="px-4 py-3">Eligible Base</th>
                <th className="px-4 py-3">Discount Rule</th>
                <th className="px-4 py-3">Status</th>
              </tr>
            </thead>
            <tbody className="divide-y divide-slate-100">
              {data.pricing_versions.map((version) => (
                <tr key={version.id} className="hover:bg-slate-50/80 transition-colors">
                  <td className="px-4 py-3 font-bold text-slate-900">v{version.version}</td>
                  <td className="px-4 py-3 text-slate-700">
                    {new Date(version.effective_from).toLocaleString()}
                  </td>
                  <td className="px-4 py-3 text-slate-700">
                    {version.effective_until ? (
                      new Date(version.effective_until).toLocaleString()
                    ) : (
                      <Badge className="bg-[#16A34A] text-white text-[10px] py-0 px-2 font-bold uppercase">
                        Current
                      </Badge>
                    )}
                  </td>
                  <td className="px-4 py-3 font-semibold text-slate-900">{version.percent}</td>
                  <td className="px-4 py-3 text-slate-700 capitalize">
                    {version.eligible_value_components.join(' + ')}
                  </td>
                  <td className="px-4 py-3 text-slate-600 capitalize">
                    {version.discount_treatment.replace(/_/g, ' ')}
                  </td>
                  <td className="px-4 py-3">
                    {version.used ? (
                      <span className="text-slate-600 font-medium">Applied to orders</span>
                    ) : (
                      <span className="text-slate-400">Not yet evaluated</span>
                    )}
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      </section>

      {/* Dialog: Change Pricing Form */}
      {showPricingModal && (
        <ChangePricingDialog
          businessId={businessId}
          currentPricing={currentPricing}
          onClose={() => setShowPricingModal(false)}
          onSuccess={() => {
            setShowPricingModal(false);
            onRefresh();
          }}
        />
      )}

      {/* Dialog: Pause / Resume Confirmation */}
      {showPauseConfirm && (
        <Dialog open={true} onOpenChange={(open) => !open && setShowPauseConfirm(false)}>
          <DialogContent className="max-w-md">
            <DialogHeader>
              <DialogTitle className="text-base font-bold text-slate-900">
                {data.billing_status === 'active' ? 'Pause Commercial Billing' : 'Resume Commercial Billing'}
              </DialogTitle>
              <DialogDescription className="text-xs text-slate-500">
                {data.billing_status === 'active'
                  ? 'Completed orders during the paused period will be marked as excluded from billing.'
                  : 'Completed orders will resume being evaluated and charged according to the active pricing version.'}
              </DialogDescription>
            </DialogHeader>
            <div className="space-y-3 py-2">
              <label htmlFor="pause-reason-input" className="block text-xs font-semibold text-slate-700">
                Reason for state change <span className="text-rose-500">*</span>
              </label>
              <input
                id="pause-reason-input"
                type="text"
                value={pauseReason}
                onChange={(e) => setPauseReason(e.target.value)}
                placeholder="e.g. Temporary commercial holiday arrangement"
                className="w-full rounded-xl border border-slate-200 px-3 py-2 text-xs text-slate-900 focus:border-[#16A34A] focus:outline-none"
              />
            </div>
            <DialogFooter className="gap-2 sm:gap-0">
              <Button
                type="button"
                variant="outline"
                size="sm"
                onClick={() => setShowPauseConfirm(false)}
                className="rounded-xl text-xs h-9"
              >
                Cancel
              </Button>
              <Button
                type="button"
                size="sm"
                disabled={!pauseReason.trim() || statusMutation.isPending}
                onClick={() =>
                  statusMutation.mutate(data.billing_status === 'active' ? 'paused' : 'active')
                }
                className={`rounded-xl text-xs h-9 text-white ${
                  data.billing_status === 'active'
                    ? 'bg-amber-600 hover:bg-amber-700'
                    : 'bg-[#16A34A] hover:bg-[#15803D]'
                }`}
              >
                {statusMutation.isPending ? 'Updating…' : 'Confirm'}
              </Button>
            </DialogFooter>
          </DialogContent>
        </Dialog>
      )}
    </div>
  );
}

// ----------------------------------------------------------------------
// 1.1 Change Pricing Dialog (Structured Form)
// ----------------------------------------------------------------------

function ChangePricingDialog({
  businessId,
  currentPricing,
  onClose,
  onSuccess,
}: {
  businessId: string;
  currentPricing?: PricingVersion;
  onClose: () => void;
  onSuccess: () => void;
}) {
  const [ratePercent, setRatePercent] = useState<string>(
    currentPricing ? String(currentPricing.rate_basis_points / 100) : '2.50'
  );
  const [baseType, setBaseType] = useState<'items' | 'total'>(
    currentPricing?.eligible_value_components.includes('total') ? 'total' : 'items'
  );
  const [includeDelivery, setIncludeDelivery] = useState<boolean>(
    currentPricing ? currentPricing.eligible_value_components.includes('delivery') : false
  );
  const [discountTreatment, setDiscountTreatment] = useState<'after_discount' | 'before_discount'>(
    currentPricing?.discount_treatment === 'before_discount' ? 'before_discount' : 'after_discount'
  );
  const [effectiveFrom, setEffectiveFrom] = useState<string>(() => {
    const d = new Date();
    d.setMinutes(d.getMinutes() + 1);
    return d.toISOString().slice(0, 16);
  });
  const [reason, setReason] = useState<string>('');
  const [selectedSources, setSelectedSources] = useState<string[]>(
    currentPricing?.billable_sources ?? ['whatsapp_ai', 'web', 'table_qr', 'manual', 'admin']
  );

  const supersedeMutation = useMutation({
    mutationFn: () => {
      // Build canonical eligible_value_components
      const components: string[] = [];
      if (baseType === 'total') {
        components.push('total');
      } else {
        components.push('items');
        if (includeDelivery) {
          components.push('delivery');
        }
      }

      const basisPoints = Math.round(parseFloat(ratePercent) * 100);

      return commercialBillingAdminApi.supersedePricing(businessId, {
        rate_basis_points: basisPoints,
        billing_model: 'percentage',
        charge_trigger: 'completed',
        billing_cycle: 'per_order',
        eligible_value_components: components,
        billable_sources: selectedSources,
        discount_treatment: discountTreatment,
        effective_from: new Date(effectiveFrom).toISOString(),
        currency: currentPricing?.currency ?? 'PKR',
        reason: reason.trim(),
      });
    },
    onSuccess: () => {
      toast.success('New commercial pricing version created');
      onSuccess();
    },
    onError: (err: Error) => {
      toast.error(`Pricing creation failed: ${err.message}`);
    },
  });

  const toggleSource = (src: string) => {
    setSelectedSources((prev) =>
      prev.includes(src) ? prev.filter((s) => s !== src) : [...prev, src]
    );
  };

  const isFormValid =
    Boolean(ratePercent) &&
    parseFloat(ratePercent) >= 0 &&
    Boolean(effectiveFrom) &&
    Boolean(reason.trim()) &&
    selectedSources.length > 0;

  return (
    <Dialog open={true} onOpenChange={(open) => !open && onClose()}>
      <DialogContent className="max-w-xl max-h-[90vh] overflow-y-auto">
        <DialogHeader>
          <DialogTitle className="text-base font-bold text-slate-900">
            Create Superseding Pricing Version
          </DialogTitle>
          <DialogDescription className="text-xs text-slate-500">
            This creates a NEW pricing contract. The existing version will be closed at the specified effective instant.
            Historical order evaluations and already finalized statements are preserved unchanged.
          </DialogDescription>
        </DialogHeader>

        <div className="space-y-4 py-2 text-xs">
          {/* Rate % */}
          <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
            <div>
              <label htmlFor="rate-percent-input" className="block font-semibold text-slate-700 mb-1">
                Fee Rate (%) <span className="text-rose-500">*</span>
              </label>
              <input
                id="rate-percent-input"
                type="number"
                step="0.01"
                min="0"
                max="100"
                value={ratePercent}
                onChange={(e) => setRatePercent(e.target.value)}
                placeholder="2.50"
                className="w-full rounded-xl border border-slate-200 px-3 py-2 text-xs text-slate-900 focus:border-[#16A34A] focus:outline-none focus:ring-1 focus:ring-[#16A34A]"
              />
            </div>

            <div>
              <label htmlFor="effective-from-input" className="block font-semibold text-slate-700 mb-1">
                Effective Instant <span className="text-rose-500">*</span>
              </label>
              <input
                id="effective-from-input"
                type="datetime-local"
                value={effectiveFrom}
                onChange={(e) => setEffectiveFrom(e.target.value)}
                className="w-full rounded-xl border border-slate-200 px-3 py-2 text-xs text-slate-900 focus:border-[#16A34A] focus:outline-none focus:ring-1 focus:ring-[#16A34A]"
              />
            </div>
          </div>

          {/* Charging Base */}
          <div className="rounded-xl border border-slate-200 bg-slate-50/50 p-3.5 space-y-3">
            <span className="font-semibold text-slate-800 block">Eligible Value Base</span>
            <div className="grid grid-cols-2 gap-2">
              <label className="flex items-center gap-2 text-xs text-slate-700 cursor-pointer">
                <input
                  type="radio"
                  name="baseType"
                  value="items"
                  checked={baseType === 'items'}
                  onChange={() => setBaseType('items')}
                  className="text-[#16A34A] focus:ring-[#16A34A]"
                />
                <span>Item Subtotal (Items only)</span>
              </label>
              <label className="flex items-center gap-2 text-xs text-slate-700 cursor-pointer">
                <input
                  type="radio"
                  name="baseType"
                  value="total"
                  checked={baseType === 'total'}
                  onChange={() => setBaseType('total')}
                  className="text-[#16A34A] focus:ring-[#16A34A]"
                />
                <span>Final Order Total (Gross total)</span>
              </label>
            </div>

            {/* Delivery treatment - only enabled when base is items */}
            <div className="pt-2 border-t border-slate-200">
              <label
                className={`flex items-center gap-2 text-xs ${
                  baseType === 'total'
                    ? 'text-slate-400 cursor-not-allowed'
                    : 'text-slate-700 cursor-pointer'
                }`}
              >
                <input
                  type="checkbox"
                  checked={baseType === 'total' ? false : includeDelivery}
                  disabled={baseType === 'total'}
                  onChange={(e) => setIncludeDelivery(e.target.checked)}
                  className="rounded text-[#16A34A] focus:ring-[#16A34A]"
                />
                <span>Include delivery fee in charging base</span>
              </label>
              {baseType === 'total' && (
                <p className="mt-1 text-[10px] text-slate-400">
                  Delivery is already contained in the final order total. Selecting it separately would double-count.
                </p>
              )}
            </div>
          </div>

          {/* Discount treatment */}
          <div>
            <label htmlFor="discount-treatment-select" className="block font-semibold text-slate-700 mb-1">
              Discount Treatment
            </label>
            <select
              id="discount-treatment-select"
              value={discountTreatment}
              onChange={(e) =>
                setDiscountTreatment(e.target.value as 'after_discount' | 'before_discount')
              }
              className="w-full rounded-xl border border-slate-200 bg-white px-3 py-2 text-xs text-slate-900 focus:border-[#16A34A] focus:outline-none"
            >
              <option value="after_discount">After Discount (Charge on net discounted amount)</option>
              <option value="before_discount">Before Discount (Charge on pre-discount subtotal)</option>
            </select>
          </div>

          {/* Billable Sources */}
          <div>
            <span className="block font-semibold text-slate-700 mb-1.5">
              Billable Order Sources <span className="text-rose-500">*</span>
            </span>
            <div className="flex flex-wrap gap-2">
              {SOURCES.map((src) => (
                <label
                  key={src}
                  className={`inline-flex items-center gap-1.5 rounded-lg border px-2.5 py-1.5 text-xs cursor-pointer select-none ${
                    selectedSources.includes(src)
                      ? 'border-emerald-300 bg-emerald-50 text-emerald-800 font-semibold'
                      : 'border-slate-200 bg-white text-slate-600'
                  }`}
                >
                  <input
                    type="checkbox"
                    checked={selectedSources.includes(src)}
                    onChange={() => toggleSource(src)}
                    className="sr-only"
                  />
                  {src.replace(/_/g, ' ').toUpperCase()}
                </label>
              ))}
            </div>
          </div>

          {/* Reason */}
          <div>
            <label htmlFor="pricing-reason-input" className="block font-semibold text-slate-700 mb-1">
              Reason for Contract Change <span className="text-rose-500">*</span>
            </label>
            <input
              id="pricing-reason-input"
              type="text"
              value={reason}
              onChange={(e) => setReason(e.target.value)}
              placeholder="e.g. Annual renewal or revised commercial agreement"
              maxLength={500}
              className="w-full rounded-xl border border-slate-200 px-3 py-2 text-xs text-slate-900 focus:border-[#16A34A] focus:outline-none"
            />
          </div>
        </div>

        <DialogFooter className="gap-2 sm:gap-0">
          <Button type="button" variant="outline" size="sm" onClick={onClose} className="rounded-xl text-xs h-9">
            Cancel
          </Button>
          <Button
            type="button"
            size="sm"
            disabled={!isFormValid || supersedeMutation.isPending}
            onClick={() => supersedeMutation.mutate()}
            className="bg-[#16A34A] hover:bg-[#15803D] text-white rounded-xl text-xs h-9"
          >
            {supersedeMutation.isPending ? 'Saving…' : 'Save New Version'}
          </Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  );
}

// ----------------------------------------------------------------------
// 2. Orders Section Component
// ----------------------------------------------------------------------

function OrdersSection({
  query,
  search,
  setSearch,
  source,
  setSource,
  billingStatus,
  setBillingStatus,
  pricingVersion,
  setPricingVersion,
  versions,
  page,
  setPage,
  onSelectOrder,
}: {
  query: { isLoading: boolean; isError: boolean; data?: { data: OrderEntry[]; meta?: { current_page: number; last_page: number; per_page: number; total: number } }; refetch: () => void };
  search: string;
  setSearch: (v: string) => void;
  source: string;
  setSource: (v: string) => void;
  billingStatus: string;
  setBillingStatus: (v: string) => void;
  pricingVersion: string;
  setPricingVersion: (v: string) => void;
  versions: PricingVersion[];
  page: number;
  setPage: (p: number) => void;
  onSelectOrder: (id: string) => void;
}) {
  const rows = query.data?.data ?? [];

  return (
    <section className="overflow-hidden rounded-2xl border border-slate-200/80 bg-white shadow-xs">
      {/* Toolbar */}
      <div className="flex flex-wrap items-center gap-2 border-b border-slate-100 p-4 bg-slate-50/50">
        <div className="relative min-w-56 flex-1">
          <Search className="absolute left-3 top-1/2 h-3.5 w-3.5 -translate-y-1/2 text-slate-400" />
          <input
            type="text"
            value={search}
            onChange={(e) => setSearch(e.target.value)}
            placeholder="Search order number or customer…"
            className="h-9 w-full rounded-xl border border-slate-200 bg-white pl-8 pr-3 text-xs text-slate-900 placeholder:text-slate-400 focus:border-[#16A34A] focus:outline-none focus:ring-1 focus:ring-[#16A34A]"
          />
        </div>

        <select
          aria-label="Filter by order source"
          value={source}
          onChange={(e) => setSource(e.target.value)}
          className="h-9 rounded-xl border border-slate-200 bg-white px-3 text-xs text-slate-700 focus:border-[#16A34A] focus:outline-none"
        >
          <option value="">All sources</option>
          {SOURCES.map((s) => (
            <option key={s} value={s}>
              {s.replace(/_/g, ' ').toUpperCase()}
            </option>
          ))}
        </select>

        <select
          aria-label="Filter by billing status"
          value={billingStatus}
          onChange={(e) => setBillingStatus(e.target.value)}
          className="h-9 rounded-xl border border-slate-200 bg-white px-3 text-xs text-slate-700 focus:border-[#16A34A] focus:outline-none"
        >
          <option value="">All statuses</option>
          <option value="charged">Charged</option>
          <option value="excluded">Excluded</option>
          <option value="pending">Pending review</option>
        </select>

        <select
          aria-label="Filter by pricing version"
          value={pricingVersion}
          onChange={(e) => setPricingVersion(e.target.value)}
          className="h-9 rounded-xl border border-slate-200 bg-white px-3 text-xs text-slate-700 focus:border-[#16A34A] focus:outline-none"
        >
          <option value="">All pricing versions</option>
          {versions.map((v) => (
            <option key={v.id} value={v.id}>
              v{v.version} ({v.percent})
            </option>
          ))}
        </select>
      </div>

      {/* Orders Table */}
      {query.isLoading ? (
        <div className="p-5 space-y-3">
          {[1, 2, 3, 4, 5].map((i) => (
            <Skeleton key={i} className="h-12 w-full rounded-xl" />
          ))}
        </div>
      ) : query.isError ? (
        <div className="p-8 text-center text-xs text-rose-700">
          <AlertCircle className="mx-auto mb-2 h-5 w-5 text-rose-600" />
          <p>Orders could not be loaded.</p>
          <Button
            type="button"
            variant="outline"
            size="sm"
            onClick={() => query.refetch()}
            className="mt-3 rounded-xl border-rose-300 text-xs"
          >
            Retry
          </Button>
        </div>
      ) : rows.length === 0 ? (
        <div className="p-8 text-center text-xs text-slate-500">
          No commercial orders match these filters.
        </div>
      ) : (
        <>
          <div className="overflow-x-auto">
            <table className="w-full min-w-[850px] text-left text-xs">
              <thead className="border-b border-slate-100 bg-slate-50/75 text-[10px] uppercase font-bold text-slate-500 tracking-wider">
                <tr>
                  <th className="px-4 py-3">Order Number</th>
                  <th className="px-4 py-3">Completed Date</th>
                  <th className="px-4 py-3">Source</th>
                  <th className="px-4 py-3 text-right">Eligible Value</th>
                  <th className="px-4 py-3 text-right">Applied Rate</th>
                  <th className="px-4 py-3 text-right">Fee</th>
                  <th className="px-4 py-3">Status</th>
                  <th className="px-4 py-3 text-center">Action</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-slate-100">
                {rows.map((row) => (
                  <tr
                    key={row.id}
                    onClick={() => onSelectOrder(row.id)}
                    className="hover:bg-slate-50/80 cursor-pointer transition-colors"
                  >
                    <td className="px-4 py-3 font-semibold text-slate-900">{row.order_number}</td>
                    <td className="px-4 py-3 text-slate-600">
                      {row.date ? new Date(row.date).toLocaleString() : '—'}
                    </td>
                    <td className="px-4 py-3 text-slate-700">{row.source_label}</td>
                    <td className="px-4 py-3 text-right font-medium text-slate-900">
                      {row.eligible_value.formatted}
                    </td>
                    <td className="px-4 py-3 text-right text-slate-700">
                      {row.applied_rate?.percent ?? '—'}
                    </td>
                    <td className="px-4 py-3 text-right font-bold text-slate-900">{row.fee.formatted}</td>
                    <td className="px-4 py-3">
                      <AiStatusBadge status={row.billing_status} />
                      {row.exclusion_reason && (
                        <div className="text-[11px] text-slate-400 mt-0.5">
                          {REASON_LABELS[row.exclusion_reason] ?? row.exclusion_reason}
                        </div>
                      )}
                    </td>
                    <td className="px-4 py-3 text-center">
                      <Button
                        type="button"
                        variant="ghost"
                        size="sm"
                        onClick={(e) => {
                          e.stopPropagation();
                          onSelectOrder(row.id);
                        }}
                        className="text-xs h-7 px-2 text-slate-600 hover:text-[#16A34A]"
                      >
                        <Eye className="h-3.5 w-3.5" />
                      </Button>
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>

          {query.data?.meta && (
            <div className="flex items-center justify-between border-t border-slate-100 p-4 text-xs text-slate-500">
              <span>
                Showing {Math.min((query.data.meta.current_page - 1) * query.data.meta.per_page + 1, query.data.meta.total)}–
                {Math.min(query.data.meta.current_page * query.data.meta.per_page, query.data.meta.total)} of{' '}
                {query.data.meta.total} orders
              </span>
              <div className="flex items-center gap-2">
                <Button
                  type="button"
                  variant="outline"
                  size="sm"
                  disabled={page <= 1}
                  onClick={() => setPage(page - 1)}
                  className="rounded-xl border-slate-200 text-xs h-8 px-3"
                >
                  Previous
                </Button>
                <span className="text-slate-700 font-semibold text-xs">
                  {query.data.meta.current_page} / {query.data.meta.last_page || 1}
                </span>
                <Button
                  type="button"
                  variant="outline"
                  size="sm"
                  disabled={page >= query.data.meta.last_page}
                  onClick={() => setPage(page + 1)}
                  className="rounded-xl border-slate-200 text-xs h-8 px-3"
                >
                  Next
                </Button>
              </div>
            </div>
          )}
        </>
      )}
    </section>
  );
}

// ----------------------------------------------------------------------
// 3. Statements Section Component
// ----------------------------------------------------------------------

function StatementsSection({
  businessId,
  query,
  search,
  setSearch,
  status,
  setStatus,
  collectionStatus,
  setCollectionStatus,
  page,
  setPage,
  onSelectStatement,
  onRefresh,
}: {
  businessId: string;
  query: { isLoading: boolean; isError: boolean; data?: { data: Statement[]; meta?: { current_page: number; last_page: number; per_page: number; total: number } }; refetch: () => void };
  search: string;
  setSearch: (v: string) => void;
  status: string;
  setStatus: (v: string) => void;
  collectionStatus: string;
  setCollectionStatus: (v: string) => void;
  page: number;
  setPage: (p: number) => void;
  onSelectStatement: (id: string) => void;
  onRefresh: () => void;
}) {
  const [showGenerateModal, setShowGenerateModal] = useState(false);

  return (
    <div className="space-y-5">
      {/* Statements Table Card */}
      <section className="overflow-hidden rounded-2xl border border-slate-200/80 bg-white shadow-xs">
        <div className="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between border-b border-slate-100 p-5">
          <div>
            <h3 className="text-sm font-bold text-slate-900">Billing Statements</h3>
            <p className="text-xs text-slate-500">
              Aggregated monthly statements, finalization states, adjustments, and collection receipts.
            </p>
          </div>
          <Button
            type="button"
            onClick={() => setShowGenerateModal(true)}
            className="bg-[#16A34A] hover:bg-[#15803D] text-white text-xs font-semibold rounded-xl h-9 px-4"
          >
            <Plus className="mr-1.5 h-3.5 w-3.5" /> Generate Statement
          </Button>
        </div>

        {/* Toolbar */}
        <div className="flex flex-wrap items-center gap-2 border-b border-slate-100 p-3.5 bg-slate-50/50">
          <div className="relative min-w-48 flex-1">
            <Search className="absolute left-3 top-1/2 h-3.5 w-3.5 -translate-y-1/2 text-slate-400" />
            <input
              type="text"
              value={search}
              onChange={(e) => setSearch(e.target.value)}
              placeholder="Search statement number…"
              className="h-8.5 w-full rounded-lg border border-slate-200 bg-white pl-8 pr-3 text-xs text-slate-900 placeholder:text-slate-400 focus:border-[#16A34A] focus:outline-none"
            />
          </div>

          <select
            aria-label="Filter statements by status"
            value={status}
            onChange={(e) => setStatus(e.target.value)}
            className="h-8.5 rounded-lg border border-slate-200 bg-white px-2.5 text-xs text-slate-700 focus:border-[#16A34A] focus:outline-none"
          >
            <option value="">All statuses</option>
            <option value="open">Open</option>
            <option value="finalized">Finalized</option>
          </select>

          <select
            aria-label="Filter statements by collection status"
            value={collectionStatus}
            onChange={(e) => setCollectionStatus(e.target.value)}
            className="h-8.5 rounded-lg border border-slate-200 bg-white px-2.5 text-xs text-slate-700 focus:border-[#16A34A] focus:outline-none"
          >
            <option value="">All collections</option>
            <option value="unpaid">Unpaid</option>
            <option value="partial">Partial</option>
            <option value="paid">Paid</option>
          </select>
        </div>

        {/* Table */}
        {query.isLoading ? (
          <div className="p-5 space-y-3">
            {[1, 2, 3, 4].map((i) => (
              <Skeleton key={i} className="h-12 w-full rounded-xl" />
            ))}
          </div>
        ) : query.isError ? (
          <div className="p-8 text-center text-xs text-rose-700">
            <AlertCircle className="mx-auto mb-2 h-5 w-5 text-rose-600" />
            <p>Statements could not be loaded.</p>
            <Button
              type="button"
              variant="outline"
              size="sm"
              onClick={() => query.refetch()}
              className="mt-3 rounded-xl border-rose-300 text-xs"
            >
              Retry
            </Button>
          </div>
        ) : query.data?.data.length === 0 ? (
          <div className="p-8 text-center text-xs text-slate-500">
            No statements found for this business.
          </div>
        ) : (
          <>
            <div className="overflow-x-auto">
              <table className="w-full min-w-[850px] text-left text-xs">
                <thead className="border-b border-slate-100 bg-slate-50/75 text-[10px] uppercase font-bold text-slate-500 tracking-wider">
                  <tr>
                    <th className="px-4 py-3">Statement</th>
                    <th className="px-4 py-3">Period</th>
                    <th className="px-4 py-3 text-right">Orders</th>
                    <th className="px-4 py-3 text-right">Gross Fee</th>
                    <th className="px-4 py-3 text-right">Adjustments</th>
                    <th className="px-4 py-3 text-right">Final Payable</th>
                    <th className="px-4 py-3 text-right">Outstanding</th>
                    <th className="px-4 py-3">Status</th>
                    <th className="px-4 py-3">Collection</th>
                    <th className="px-4 py-3 text-center">Action</th>
                  </tr>
                </thead>
                <tbody className="divide-y divide-slate-100">
                  {query.data?.data.map((stmt) => (
                    <tr
                      key={stmt.id}
                      onClick={() => onSelectStatement(stmt.id)}
                      className="hover:bg-slate-50/80 cursor-pointer transition-colors"
                    >
                      <td className="px-4 py-3 font-semibold text-slate-900">{stmt.statement_number}</td>
                      <td className="px-4 py-3 text-slate-600">
                        {new Date(stmt.period.start).toLocaleDateString()} –{' '}
                        {new Date(stmt.period.end).toLocaleDateString()}
                      </td>
                      <td className="px-4 py-3 text-right font-medium text-slate-900">
                        {stmt.billable_orders}
                      </td>
                      <td className="px-4 py-3 text-right text-slate-700">{stmt.gross_fee.formatted}</td>
                      <td className="px-4 py-3 text-right text-slate-700">{stmt.adjustments.formatted}</td>
                      <td className="px-4 py-3 text-right font-bold text-slate-900">
                        {stmt.final_payable.formatted}
                      </td>
                      <td className="px-4 py-3 text-right font-bold">
                        {stmt.outstanding.minor > 0 ? (
                          <span className="text-amber-700">{stmt.outstanding.formatted}</span>
                        ) : (
                          stmt.outstanding.formatted
                        )}
                      </td>
                      <td className="px-4 py-3">
                        <AiStatusBadge status={stmt.statement_status} />
                      </td>
                      <td className="px-4 py-3">
                        <AiStatusBadge status={stmt.collection_status} />
                      </td>
                      <td className="px-4 py-3 text-center">
                        <Button
                          type="button"
                          variant="ghost"
                          size="sm"
                          onClick={(e) => {
                            e.stopPropagation();
                            onSelectStatement(stmt.id);
                          }}
                          className="text-xs h-7 px-2 text-slate-600 hover:text-[#16A34A]"
                        >
                          <Eye className="h-3.5 w-3.5" />
                        </Button>
                      </td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>

            {query.data?.meta && (
              <div className="flex items-center justify-between border-t border-slate-100 p-4 text-xs text-slate-500">
                <span>
                  Showing {Math.min((query.data.meta.current_page - 1) * query.data.meta.per_page + 1, query.data.meta.total)}–
                  {Math.min(query.data.meta.current_page * query.data.meta.per_page, query.data.meta.total)} of{' '}
                  {query.data.meta.total} statements
                </span>
                <div className="flex items-center gap-2">
                  <Button
                    type="button"
                    variant="outline"
                    size="sm"
                    disabled={page <= 1}
                    onClick={() => setPage(page - 1)}
                    className="rounded-xl border-slate-200 text-xs h-8 px-3"
                  >
                    Previous
                  </Button>
                  <span className="text-slate-700 font-semibold text-xs">
                    {query.data.meta.current_page} / {query.data.meta.last_page || 1}
                  </span>
                  <Button
                    type="button"
                    variant="outline"
                    size="sm"
                    disabled={page >= query.data.meta.last_page}
                    onClick={() => setPage(page + 1)}
                    className="rounded-xl border-slate-200 text-xs h-8 px-3"
                  >
                    Next
                  </Button>
                </div>
              </div>
            )}
          </>
        )}
      </section>

      {/* Dialog: Generate Statement */}
      {showGenerateModal && (
        <GenerateStatementDialog
          businessId={businessId}
          onClose={() => setShowGenerateModal(false)}
          onSuccess={() => {
            setShowGenerateModal(false);
            onRefresh();
          }}
        />
      )}
    </div>
  );
}

// ----------------------------------------------------------------------
// 3.1 Generate Statement Dialog
// ----------------------------------------------------------------------

function GenerateStatementDialog({
  businessId,
  onClose,
  onSuccess,
}: {
  businessId: string;
  onClose: () => void;
  onSuccess: () => void;
}) {
  const now = new Date();
  const defaultStart = new Date(Date.UTC(now.getUTCFullYear(), now.getUTCMonth() - 1, 1))
    .toISOString()
    .slice(0, 16);
  const defaultEnd = new Date(Date.UTC(now.getUTCFullYear(), now.getUTCMonth(), 1))
    .toISOString()
    .slice(0, 16);

  const [start, setStart] = useState<string>(defaultStart);
  const [end, setEnd] = useState<string>(defaultEnd);

  const generateMutation = useMutation({
    mutationFn: () =>
      commercialBillingAdminApi.generateStatement(businessId, {
        period_start: new Date(start).toISOString(),
        period_end: new Date(end).toISOString(),
      }),
    onSuccess: (stmt) => {
      toast.success(`Statement ${stmt.statement_number} generated`);
      onSuccess();
    },
    onError: (err: Error) => {
      toast.error(`Statement generation failed: ${err.message}`);
    },
  });

  const isValid = Boolean(start) && Boolean(end) && new Date(start) < new Date(end);

  return (
    <Dialog open={true} onOpenChange={(open) => !open && onClose()}>
      <DialogContent className="max-w-md">
        <DialogHeader>
          <DialogTitle className="text-base font-bold text-slate-900">
            Generate Billing Statement
          </DialogTitle>
          <DialogDescription className="text-xs text-slate-500">
            Computes billable orders and aggregates charges for a closed [start, end) period. Repeating the same period refreshes the open statement.
          </DialogDescription>
        </DialogHeader>

        <div className="space-y-3 py-2 text-xs">
          <div>
            <label htmlFor="stmt-period-start-input" className="block font-semibold text-slate-700 mb-1">
              Period Start (UTC) <span className="text-rose-500">*</span>
            </label>
            <input
              id="stmt-period-start-input"
              type="datetime-local"
              value={start}
              onChange={(e) => setStart(e.target.value)}
              className="w-full rounded-xl border border-slate-200 px-3 py-2 text-xs text-slate-900 focus:border-[#16A34A] focus:outline-none"
            />
          </div>
          <div>
            <label htmlFor="stmt-period-end-input" className="block font-semibold text-slate-700 mb-1">
              Period End (UTC) <span className="text-rose-500">*</span>
            </label>
            <input
              id="stmt-period-end-input"
              type="datetime-local"
              value={end}
              onChange={(e) => setEnd(e.target.value)}
              className="w-full rounded-xl border border-slate-200 px-3 py-2 text-xs text-slate-900 focus:border-[#16A34A] focus:outline-none"
            />
          </div>
        </div>

        <DialogFooter className="gap-2 sm:gap-0">
          <Button type="button" variant="outline" size="sm" onClick={onClose} className="rounded-xl text-xs h-9">
            Cancel
          </Button>
          <Button
            type="button"
            size="sm"
            disabled={!isValid || generateMutation.isPending}
            onClick={() => generateMutation.mutate()}
            className="bg-[#16A34A] hover:bg-[#15803D] text-white rounded-xl text-xs h-9"
          >
            {generateMutation.isPending ? 'Generating…' : 'Generate'}
          </Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  );
}

// ----------------------------------------------------------------------
// 3.2 Statement Detail & Financial Action Modal
// ----------------------------------------------------------------------

function StatementDetailModal({
  businessId,
  statement,
  onClose,
  onRefresh,
}: {
  businessId: string;
  statement: Statement;
  onClose: () => void;
  onRefresh: () => void;
}) {
  // Action states
  const [showFinalize, setShowFinalize] = useState(false);
  const [finalizeReason, setFinalizeReason] = useState('');

  const [showCollect, setShowCollect] = useState(false);
  const [paymentAmount, setPaymentAmount] = useState('');
  const [paymentMethod, setPaymentMethod] = useState('bank_transfer');
  const [paymentRef, setPaymentRef] = useState('');
  const [paymentNotes, setPaymentNotes] = useState('');

  const [showAdjustment, setShowAdjustment] = useState(false);
  const [adjustmentAmount, setAdjustmentAmount] = useState('');
  const [adjustmentReason, setAdjustmentReason] = useState('');
  const [adjustmentRef, setAdjustmentRef] = useState('');

  // Reversals
  const [reversingCollectionId, setReversingCollectionId] = useState<string | null>(null);
  const [reversingAdjustmentId, setReversingAdjustmentId] = useState<string | null>(null);
  const [reversalReason, setReversalReason] = useState('');

  // Mutations
  const finalizeMutation = useMutation({
    mutationFn: () => commercialBillingAdminApi.finalize(businessId, statement.id, finalizeReason),
    onSuccess: () => {
      toast.success(`Statement ${statement.statement_number} finalized`);
      setShowFinalize(false);
      setFinalizeReason('');
      onRefresh();
    },
    onError: (err: Error) => toast.error(err.message),
  });

  const collectMutation = useMutation({
    mutationFn: () =>
      commercialBillingAdminApi.collect(businessId, statement.id, {
        amount_minor: Math.round(parseFloat(paymentAmount) * 100),
        payment_method: paymentMethod,
        reference: paymentRef || undefined,
        notes: paymentNotes || undefined,
      }),
    onSuccess: () => {
      toast.success('Collection recorded successfully');
      setShowCollect(false);
      setPaymentAmount('');
      setPaymentRef('');
      setPaymentNotes('');
      onRefresh();
    },
    onError: (err: Error) => toast.error(err.message),
  });

  const adjustMutation = useMutation({
    mutationFn: () =>
      commercialBillingAdminApi.addAdjustment(businessId, {
        statement_id: statement.id,
        amount_minor: Math.round(parseFloat(adjustmentAmount) * 100),
        adjustment_type: 'manual_adjustment',
        reason: adjustmentReason,
        reference: adjustmentRef || undefined,
        currency: statement.currency,
      }),
    onSuccess: () => {
      toast.success('Adjustment applied');
      setShowAdjustment(false);
      setAdjustmentAmount('');
      setAdjustmentReason('');
      setAdjustmentRef('');
      onRefresh();
    },
    onError: (err: Error) => toast.error(err.message),
  });

  const reverseCollectionMutation = useMutation({
    mutationFn: (collectionId: string) =>
      commercialBillingAdminApi.reverseCollection(businessId, collectionId, reversalReason),
    onSuccess: () => {
      toast.success('Collection payment reversed');
      setReversingCollectionId(null);
      setReversalReason('');
      onRefresh();
    },
    onError: (err: Error) => toast.error(err.message),
  });

  const reverseAdjustmentMutation = useMutation({
    mutationFn: (adjustmentId: string) =>
      commercialBillingAdminApi.reverseAdjustment(businessId, adjustmentId, reversalReason),
    onSuccess: () => {
      toast.success('Adjustment reversed');
      setReversingAdjustmentId(null);
      setReversalReason('');
      onRefresh();
    },
    onError: (err: Error) => toast.error(err.message),
  });

  const metrics = [
    { label: 'Billable Orders', value: String(statement.billable_orders) },
    { label: 'Eligible Value', value: statement.eligible_order_value.formatted },
    { label: 'Gross Fee', value: statement.gross_fee.formatted },
    { label: 'Adjustments', value: statement.adjustments.formatted },
    { label: 'Final Payable', value: statement.final_payable.formatted },
    { label: 'Collected', value: statement.settled.formatted },
    { label: 'Outstanding', value: statement.outstanding.formatted, alert: statement.outstanding.minor > 0 },
  ];

  return (
    <Dialog open={true} onOpenChange={(open) => !open && onClose()}>
      <DialogContent className="max-w-3xl max-h-[90vh] overflow-y-auto">
        <DialogHeader className="border-b border-slate-100 pb-3">
          <div className="flex items-start justify-between">
            <div>
              <p className="text-xs font-bold uppercase tracking-wider text-[#16A34A]">
                Statement Accounting
              </p>
              <DialogTitle className="text-lg font-bold text-slate-900">
                {statement.statement_number}
              </DialogTitle>
              <DialogDescription className="text-xs text-slate-500">
                Period: {new Date(statement.period.start).toLocaleDateString()} –{' '}
                {new Date(statement.period.end).toLocaleDateString()}
              </DialogDescription>
            </div>
            <div className="flex items-center gap-2">
              <AiStatusBadge status={statement.statement_status} />
              <AiStatusBadge status={statement.collection_status} />
            </div>
          </div>
        </DialogHeader>

        <div className="space-y-5 py-2 text-xs">
          {/* Financial summary grid */}
          <div className="grid grid-cols-2 gap-2.5 sm:grid-cols-4">
            {metrics.map((m) => (
              <div
                key={m.label}
                className={`rounded-xl border p-3 ${
                  m.alert ? 'border-amber-300 bg-amber-50/40' : 'border-slate-200/80 bg-slate-50/50'
                }`}
              >
                <div className="text-[10px] uppercase font-semibold text-slate-400">{m.label}</div>
                <div className="mt-1 text-sm font-bold text-slate-900">{m.value}</div>
              </div>
            ))}
          </div>

          {/* Action buttons */}
          <div className="flex flex-wrap items-center gap-2 border-y border-slate-100 py-3">
            {statement.statement_status === 'open' && (
              <>
                <Button
                  type="button"
                  size="sm"
                  onClick={() => setShowFinalize(true)}
                  className="bg-slate-900 hover:bg-slate-800 text-white rounded-xl text-xs h-8 px-3"
                >
                  Finalize Statement
                </Button>
                <Button
                  type="button"
                  variant="outline"
                  size="sm"
                  onClick={() => setShowAdjustment(true)}
                  className="rounded-xl border-slate-200 text-xs h-8 px-3"
                >
                  Add Adjustment / Waiver
                </Button>
              </>
            )}

            {statement.statement_status === 'finalized' && statement.outstanding.minor > 0 && (
              <Button
                type="button"
                size="sm"
                onClick={() => {
                  setPaymentAmount(String(statement.outstanding.minor / 100));
                  setShowCollect(true);
                }}
                className="bg-[#16A34A] hover:bg-[#15803D] text-white rounded-xl text-xs h-8 px-3.5"
              >
                Record Payment
              </Button>
            )}
          </div>

          {/* Collection Receipts History */}
          <div className="rounded-xl border border-slate-200 p-4 space-y-3">
            <h4 className="font-bold text-slate-900">Payment Collection History</h4>
            {(!statement.collections || statement.collections.length === 0) ? (
              <p className="text-slate-400">No payment collections recorded.</p>
            ) : (
              <div className="space-y-2">
                {statement.collections.map((c) => (
                  <div
                    key={c.id}
                    className="rounded-lg bg-slate-50 p-3 border border-slate-200/80 flex items-center justify-between"
                  >
                    <div>
                      <span className="font-bold text-slate-900">{c.amount.formatted}</span>
                      <span className="text-slate-500 ml-2 capitalize">({c.status})</span>
                      {c.reference && <span className="text-slate-400 ml-2">Ref: {c.reference}</span>}
                      <div className="text-[11px] text-slate-400 mt-0.5">
                        Recorded {new Date(c.collected_at).toLocaleString()}
                      </div>
                    </div>
                    {!c.reversal_of_id && c.status !== 'reversed' && (
                      <Button
                        type="button"
                        variant="ghost"
                        size="sm"
                        onClick={() => {
                          setReversingCollectionId(c.id);
                          setReversalReason('');
                        }}
                        className="text-xs text-rose-600 hover:text-rose-700 hover:bg-rose-50 h-7 px-2"
                      >
                        Reverse Payment
                      </Button>
                    )}
                  </div>
                ))}
              </div>
            )}
          </div>

          {/* Adjustment History */}
          <div className="rounded-xl border border-slate-200 p-4 space-y-3">
            <h4 className="font-bold text-slate-900">Adjustment History</h4>
            {(!statement.adjustment_history || statement.adjustment_history.length === 0) ? (
              <p className="text-slate-400">No adjustments applied.</p>
            ) : (
              <div className="space-y-2">
                {statement.adjustment_history.map((a) => (
                  <div
                    key={a.id}
                    className="rounded-lg bg-slate-50 p-3 border border-slate-200/80 flex items-center justify-between"
                  >
                    <div>
                      <span className="font-bold text-slate-900">{a.amount.formatted}</span>
                      <span className="text-slate-600 ml-2 font-medium">{a.reason}</span>
                      <div className="text-[11px] text-slate-400 mt-0.5">
                        Applied {new Date(a.created_at).toLocaleString()}
                      </div>
                    </div>
                    {!a.reversal_of_id && (
                      <Button
                        type="button"
                        variant="ghost"
                        size="sm"
                        onClick={() => {
                          setReversingAdjustmentId(a.id);
                          setReversalReason('');
                        }}
                        className="text-xs text-rose-600 hover:text-rose-700 hover:bg-rose-50 h-7 px-2"
                      >
                        Reverse
                      </Button>
                    )}
                  </div>
                ))}
              </div>
            )}
          </div>

          {/* Included Orders (if present) */}
          {statement.included_orders && statement.included_orders.length > 0 && (
            <div className="rounded-xl border border-slate-200 p-4 space-y-2">
              <h4 className="font-bold text-slate-900">
                Included Orders ({statement.included_orders.length})
              </h4>
              <div className="max-h-40 overflow-y-auto divide-y divide-slate-100 text-xs">
                {statement.included_orders.map((o) => (
                  <div key={o.id} className="py-2 flex items-center justify-between">
                    <div>
                      <span className="font-semibold text-slate-900">{o.order_number}</span>
                      <span className="text-slate-400 ml-2">{o.source_label}</span>
                    </div>
                    <span className="font-bold text-slate-800">{o.fee.formatted}</span>
                  </div>
                ))}
              </div>
            </div>
          )}
        </div>

        <DialogFooter>
          <Button type="button" variant="outline" size="sm" onClick={onClose} className="rounded-xl text-xs h-9">
            Close
          </Button>
        </DialogFooter>

        {/* Sub-Dialog: Finalize */}
        {showFinalize && (
          <Dialog open={true} onOpenChange={(open) => !open && setShowFinalize(false)}>
            <DialogContent className="max-w-md">
              <DialogHeader>
                <DialogTitle className="text-base font-bold text-slate-900">
                  Finalize Statement
                </DialogTitle>
                <DialogDescription className="text-xs text-slate-500">
                  Freezes order snapshot and creates permanent accounts receivable balance. Requires reason for audit.
                </DialogDescription>
              </DialogHeader>
              <div className="py-2 space-y-2 text-xs">
                <label htmlFor="stmt-finalize-reason-input" className="block font-semibold text-slate-700">
                  Reason <span className="text-rose-500">*</span>
                </label>
                <input
                  id="stmt-finalize-reason-input"
                  type="text"
                  value={finalizeReason}
                  onChange={(e) => setFinalizeReason(e.target.value)}
                  placeholder="e.g. End of monthly billing reconciliation"
                  className="w-full rounded-xl border border-slate-200 px-3 py-2 text-xs text-slate-900 focus:border-[#16A34A] focus:outline-none"
                />
              </div>
              <DialogFooter className="gap-2 sm:gap-0">
                <Button
                  type="button"
                  variant="outline"
                  size="sm"
                  onClick={() => setShowFinalize(false)}
                  className="rounded-xl text-xs h-9"
                >
                  Cancel
                </Button>
                <Button
                  type="button"
                  size="sm"
                  disabled={!finalizeReason.trim() || finalizeMutation.isPending}
                  onClick={() => finalizeMutation.mutate()}
                  className="bg-slate-900 hover:bg-slate-800 text-white rounded-xl text-xs h-9"
                >
                  {finalizeMutation.isPending ? 'Finalizing…' : 'Finalize Statement'}
                </Button>
              </DialogFooter>
            </DialogContent>
          </Dialog>
        )}

        {/* Sub-Dialog: Record Collection */}
        {showCollect && (
          <Dialog open={true} onOpenChange={(open) => !open && setShowCollect(false)}>
            <DialogContent className="max-w-md">
              <DialogHeader>
                <DialogTitle className="text-base font-bold text-slate-900">
                  Record Payment Collection
                </DialogTitle>
                <DialogDescription className="text-xs text-slate-500">
                  Record verified receipt for statement {statement.statement_number}.
                </DialogDescription>
              </DialogHeader>
              <div className="space-y-3 py-2 text-xs">
                <div>
                  <label htmlFor="payment-amount-input" className="block font-semibold text-slate-700 mb-1">
                    Amount (PKR) <span className="text-rose-500">*</span>
                  </label>
                  <input
                    id="payment-amount-input"
                    type="number"
                    step="0.01"
                    min="0.01"
                    value={paymentAmount}
                    onChange={(e) => setPaymentAmount(e.target.value)}
                    className="w-full rounded-xl border border-slate-200 px-3 py-2 text-xs text-slate-900 focus:border-[#16A34A] focus:outline-none"
                  />
                </div>
                <div>
                  <label htmlFor="payment-method-select" className="block font-semibold text-slate-700 mb-1">
                    Payment Method
                  </label>
                  <select
                    id="payment-method-select"
                    value={paymentMethod}
                    onChange={(e) => setPaymentMethod(e.target.value)}
                    className="w-full rounded-xl border border-slate-200 bg-white px-3 py-2 text-xs text-slate-900 focus:border-[#16A34A] focus:outline-none"
                  >
                    <option value="bank_transfer">Bank Transfer</option>
                    <option value="easypaisa">EasyPaisa</option>
                    <option value="jazzcash">JazzCash</option>
                    <option value="cash">Cash Settlement</option>
                    <option value="other">Other</option>
                  </select>
                </div>
                <div>
                  <label htmlFor="payment-ref-input" className="block font-semibold text-slate-700 mb-1">
                    Bank / Transaction Reference
                  </label>
                  <input
                    id="payment-ref-input"
                    type="text"
                    value={paymentRef}
                    onChange={(e) => setPaymentRef(e.target.value)}
                    placeholder="e.g. FT260100123456"
                    className="w-full rounded-xl border border-slate-200 px-3 py-2 text-xs text-slate-900 focus:border-[#16A34A] focus:outline-none"
                  />
                </div>
                <div>
                  <label htmlFor="payment-notes-input" className="block font-semibold text-slate-700 mb-1">
                    Internal Notes
                  </label>
                  <input
                    id="payment-notes-input"
                    type="text"
                    value={paymentNotes}
                    onChange={(e) => setPaymentNotes(e.target.value)}
                    placeholder="Optional notes"
                    className="w-full rounded-xl border border-slate-200 px-3 py-2 text-xs text-slate-900 focus:border-[#16A34A] focus:outline-none"
                  />
                </div>
              </div>
              <DialogFooter className="gap-2 sm:gap-0">
                <Button
                  type="button"
                  variant="outline"
                  size="sm"
                  onClick={() => setShowCollect(false)}
                  className="rounded-xl text-xs h-9"
                >
                  Cancel
                </Button>
                <Button
                  type="button"
                  size="sm"
                  disabled={!paymentAmount || parseFloat(paymentAmount) <= 0 || collectMutation.isPending}
                  onClick={() => collectMutation.mutate()}
                  className="bg-[#16A34A] hover:bg-[#15803D] text-white rounded-xl text-xs h-9"
                >
                  {collectMutation.isPending ? 'Recording…' : 'Record Receipt'}
                </Button>
              </DialogFooter>
            </DialogContent>
          </Dialog>
        )}

        {/* Sub-Dialog: Add Adjustment */}
        {showAdjustment && (
          <Dialog open={true} onOpenChange={(open) => !open && setShowAdjustment(false)}>
            <DialogContent className="max-w-md">
              <DialogHeader>
                <DialogTitle className="text-base font-bold text-slate-900">
                  Add Adjustment / Waiver
                </DialogTitle>
                <DialogDescription className="text-xs text-slate-500">
                  Enter negative amount for credit/waiver (e.g. -500.00) or positive amount for additional charges.
                </DialogDescription>
              </DialogHeader>
              <div className="space-y-3 py-2 text-xs">
                <div>
                  <label htmlFor="adj-amount-input" className="block font-semibold text-slate-700 mb-1">
                    Amount (PKR) <span className="text-rose-500">*</span>
                  </label>
                  <input
                    id="adj-amount-input"
                    type="number"
                    step="0.01"
                    value={adjustmentAmount}
                    onChange={(e) => setAdjustmentAmount(e.target.value)}
                    placeholder="-500.00"
                    className="w-full rounded-xl border border-slate-200 px-3 py-2 text-xs text-slate-900 focus:border-[#16A34A] focus:outline-none"
                  />
                </div>
                <div>
                  <label htmlFor="adj-reason-input" className="block font-semibold text-slate-700 mb-1">
                    Reason <span className="text-rose-500">*</span>
                  </label>
                  <input
                    id="adj-reason-input"
                    type="text"
                    value={adjustmentReason}
                    onChange={(e) => setAdjustmentReason(e.target.value)}
                    placeholder="e.g. Promotional goodwill credit"
                    className="w-full rounded-xl border border-slate-200 px-3 py-2 text-xs text-slate-900 focus:border-[#16A34A] focus:outline-none"
                  />
                </div>
                <div>
                  <label htmlFor="adj-ref-input" className="block font-semibold text-slate-700 mb-1">
                    Reference
                  </label>
                  <input
                    id="adj-ref-input"
                    type="text"
                    value={adjustmentRef}
                    onChange={(e) => setAdjustmentRef(e.target.value)}
                    placeholder="Optional ticket / agreement #"
                    className="w-full rounded-xl border border-slate-200 px-3 py-2 text-xs text-slate-900 focus:border-[#16A34A] focus:outline-none"
                  />
                </div>
              </div>
              <DialogFooter className="gap-2 sm:gap-0">
                <Button
                  type="button"
                  variant="outline"
                  size="sm"
                  onClick={() => setShowAdjustment(false)}
                  className="rounded-xl text-xs h-9"
                >
                  Cancel
                </Button>
                <Button
                  type="button"
                  size="sm"
                  disabled={!adjustmentAmount || !adjustmentReason.trim() || adjustMutation.isPending}
                  onClick={() => adjustMutation.mutate()}
                  className="bg-slate-900 hover:bg-slate-800 text-white rounded-xl text-xs h-9"
                >
                  {adjustMutation.isPending ? 'Applying…' : 'Apply Adjustment'}
                </Button>
              </DialogFooter>
            </DialogContent>
          </Dialog>
        )}

        {/* Sub-Dialog: Reverse Collection */}
        {reversingCollectionId && (
          <Dialog open={true} onOpenChange={(open) => !open && setReversingCollectionId(null)}>
            <DialogContent className="max-w-md">
              <DialogHeader>
                <DialogTitle className="text-base font-bold text-rose-700">
                  Reverse Payment Collection
                </DialogTitle>
                <DialogDescription className="text-xs text-slate-500">
                  This reverses the recorded collection and restores the outstanding statement balance.
                </DialogDescription>
              </DialogHeader>
              <div className="py-2 space-y-2 text-xs">
                <label htmlFor="rev-coll-reason-input" className="block font-semibold text-slate-700">
                  Reason for reversal <span className="text-rose-500">*</span>
                </label>
                <input
                  id="rev-coll-reason-input"
                  type="text"
                  value={reversalReason}
                  onChange={(e) => setReversalReason(e.target.value)}
                  placeholder="e.g. Bank chargeback or duplicate record"
                  className="w-full rounded-xl border border-slate-200 px-3 py-2 text-xs text-slate-900 focus:border-[#16A34A] focus:outline-none"
                />
              </div>
              <DialogFooter className="gap-2 sm:gap-0">
                <Button
                  type="button"
                  variant="outline"
                  size="sm"
                  onClick={() => setReversingCollectionId(null)}
                  className="rounded-xl text-xs h-9"
                >
                  Cancel
                </Button>
                <Button
                  type="button"
                  size="sm"
                  disabled={!reversalReason.trim() || reverseCollectionMutation.isPending}
                  onClick={() => reverseCollectionMutation.mutate(reversingCollectionId)}
                  className="bg-rose-600 hover:bg-rose-700 text-white rounded-xl text-xs h-9"
                >
                  {reverseCollectionMutation.isPending ? 'Reversing…' : 'Confirm Reversal'}
                </Button>
              </DialogFooter>
            </DialogContent>
          </Dialog>
        )}

        {/* Sub-Dialog: Reverse Adjustment */}
        {reversingAdjustmentId && (
          <Dialog open={true} onOpenChange={(open) => !open && setReversingAdjustmentId(null)}>
            <DialogContent className="max-w-md">
              <DialogHeader>
                <DialogTitle className="text-base font-bold text-rose-700">
                  Reverse Adjustment
                </DialogTitle>
                <DialogDescription className="text-xs text-slate-500">
                  This cancels the adjustment effect from the statement.
                </DialogDescription>
              </DialogHeader>
              <div className="py-2 space-y-2 text-xs">
                <label htmlFor="rev-adj-reason-input" className="block font-semibold text-slate-700">
                  Reason for reversal <span className="text-rose-500">*</span>
                </label>
                <input
                  id="rev-adj-reason-input"
                  type="text"
                  value={reversalReason}
                  onChange={(e) => setReversalReason(e.target.value)}
                  placeholder="e.g. Adjustment entered in error"
                  className="w-full rounded-xl border border-slate-200 px-3 py-2 text-xs text-slate-900 focus:border-[#16A34A] focus:outline-none"
                />
              </div>
              <DialogFooter className="gap-2 sm:gap-0">
                <Button
                  type="button"
                  variant="outline"
                  size="sm"
                  onClick={() => setReversingAdjustmentId(null)}
                  className="rounded-xl text-xs h-9"
                >
                  Cancel
                </Button>
                <Button
                  type="button"
                  size="sm"
                  disabled={!reversalReason.trim() || reverseAdjustmentMutation.isPending}
                  onClick={() => reverseAdjustmentMutation.mutate(reversingAdjustmentId)}
                  className="bg-rose-600 hover:bg-rose-700 text-white rounded-xl text-xs h-9"
                >
                  {reverseAdjustmentMutation.isPending ? 'Reversing…' : 'Confirm Reversal'}
                </Button>
              </DialogFooter>
            </DialogContent>
          </Dialog>
        )}
      </DialogContent>
    </Dialog>
  );
}

// ----------------------------------------------------------------------
// 4. Activity Section Component
// ----------------------------------------------------------------------

function ActivitySection({
  query,
}: {
  query: {
    isLoading: boolean;
    isError: boolean;
    data?: { data?: CommercialAuditLog[] };
  };
}) {
  const rows = query.data?.data ?? [];

  return (
    <section className="rounded-2xl border border-slate-200/80 bg-white p-6 shadow-xs">
      <div className="border-b border-slate-100 pb-4">
        <h3 className="text-sm font-bold text-slate-900">Commercial Audit Trail</h3>
        <p className="text-xs text-slate-500">
          Append-only ledger of pricing updates, statement finalizations, payments, and adjustments.
        </p>
      </div>

      {query.isLoading ? (
        <div className="mt-4 space-y-3">
          {[1, 2, 3].map((i) => (
            <Skeleton key={i} className="h-16 w-full rounded-xl" />
          ))}
        </div>
      ) : rows.length === 0 ? (
        <div className="p-8 text-center text-xs text-slate-500">
          No commercial activity logged for this business.
        </div>
      ) : (
        <div className="mt-4 space-y-3">
          {rows.map((row) => (
            <div
              key={row.id}
              className="rounded-xl border border-slate-200/80 bg-slate-50/50 p-4 text-xs space-y-1.5"
            >
              <div className="flex flex-wrap items-center justify-between gap-2">
                <span className="font-bold text-slate-900 capitalize">
                  {row.action.replace(/_/g, ' ')}
                </span>
                <span className="text-slate-400 font-mono text-[11px]">
                  {new Date(row.created_at).toLocaleString()}
                </span>
              </div>
              <div className="text-slate-600">
                <span className="font-semibold text-slate-700">Actor:</span>{' '}
                {row.actor?.name || row.actor?.email || 'System'}
                {row.reason && (
                  <span className="ml-2">
                    · <span className="font-semibold text-slate-700">Reason:</span> {row.reason}
                  </span>
                )}
                {row.reference && (
                  <span className="ml-2">
                    · <span className="font-semibold text-slate-700">Ref:</span> {row.reference}
                  </span>
                )}
              </div>

              {Boolean(row.before || row.after) && (
                <details className="pt-2 text-[11px]">
                  <summary className="cursor-pointer font-semibold text-[#16A34A] hover:underline">
                    Technical State Diff (JSON)
                  </summary>
                  <pre className="mt-2 max-h-48 overflow-auto rounded-lg bg-slate-900 p-3 text-[10px] text-slate-100 font-mono">
                    {JSON.stringify({ before: row.before, after: row.after }, null, 2)}
                  </pre>
                </details>
              )}
            </div>
          ))}
        </div>
      )}
    </section>
  );
}
