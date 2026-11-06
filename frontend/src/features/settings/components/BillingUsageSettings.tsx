import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import {
  AlertCircle,
  ArrowLeft,
  Calendar,
  Check,
  CheckCircle2,
  CircleDollarSign,
  Clock,
  Copy,
  CreditCard,
  Download,
  Eye,
  FileText,
  History,
  Info,
  Loader2,
  Plus,
  Receipt,
  Search,
  ShieldAlert,
  ShieldCheck,
  ShoppingBag,
  Upload,
  Wallet,
  X,
} from 'lucide-react';
import { useWorkspaceStore } from '../../../store/workspace.store';
import { ApiError } from '../../../api/http';
import { Badge } from '../../../components/ui/badge';
import { Button } from '../../../components/ui/button';
import { Card, CardContent } from '../../../components/ui/card';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '../../../components/ui/dialog';
import { Input } from '../../../components/ui/input';
import { Sheet, SheetContent, SheetDescription, SheetHeader, SheetTitle } from '../../../components/ui/sheet';
import { Tabs, TabsContent, TabsList, TabsTrigger } from '../../../components/ui/tabs';
import {
  commercialBillingApi,
  decimalToMinor,
  type CommercialOrderRow,
  type CommercialPayment,
  type CommercialPaymentMethod,
  type CommercialPaymentStatus,
  type CommercialReceivingAccount,
  type CommercialReceivingAccountSnapshot,
  type CommercialReminderState,
  type CommercialStatementRow,
  type Page,
} from '../api/commercialBillingApi';

const statusLabel: Record<string, string> = {
  charged: 'Charged',
  excluded: 'Excluded',
  pending: 'Pending',
};

const reasonLabel: Record<string, string> = {
  test_order: 'Test order',
  manual_source: 'Manual order',
  admin_source: 'Admin-created order',
  ambiguous_whatsapp_source: 'Ambiguous source',
  unsupported_source: 'Unsupported source',
  missing_pricing: 'Pricing not configured',
  charge_trigger_not_reached: 'Order not completed',
};

const paymentStatusConfig: Record<CommercialPaymentStatus, { label: string; variant: 'warning' | 'success' | 'danger' | 'secondary' }> = {
  pending_verification: { label: 'Pending review', variant: 'warning' },
  verified: { label: 'Verified', variant: 'success' },
  rejected: { label: 'Rejected', variant: 'danger' },
  reversed: { label: 'Reversed', variant: 'secondary' },
};

const paymentMethods: Array<{ value: CommercialPaymentMethod; label: string }> = [
  { value: 'bank_transfer', label: 'Bank Transfer' },
  { value: 'easypaisa', label: 'EasyPaisa' },
  { value: 'jazzcash', label: 'JazzCash' },
  { value: 'raast', label: 'Raast' },
  { value: 'cash', label: 'Cash' },
  { value: 'other', label: 'Other' },
];

function generateIdempotencyKey(): string {
  if (typeof crypto !== 'undefined' && typeof crypto.randomUUID === 'function') {
    return crypto.randomUUID();
  }
  return `pay_${Date.now()}_${Math.random().toString(36).slice(2, 11)}`;
}

export function BillingUsageSettings() {
  const { currentWorkspace } = useWorkspaceStore();
  const queryClient = useQueryClient();

  const [activeSubTab, setActiveSubTab] = useState<'overview' | 'orders' | 'statements' | 'payments'>('overview');

  // Orders Tab State
  const [ordersPage, setOrdersPage] = useState(1);
  const [orderSearch, setOrderSearch] = useState('');
  const [sourceFilter, setSourceFilter] = useState('');
  const [statusFilter, setStatusFilter] = useState('');
  const [selectedOrderId, setSelectedOrderId] = useState<string | null>(null);

  // Weekly Bills (Statements) Tab State
  const [statementsPage, setStatementsPage] = useState(1);
  const [statementStatus, setStatementStatus] = useState('');
  const [collectionStatus, setCollectionStatus] = useState('');
  const [selectedStatementId, setSelectedStatementId] = useState<string | null>(null);

  // Payments Tab State
  const [paymentsPage, setPaymentsPage] = useState(1);
  const [paymentStatusFilter, setPaymentStatusFilter] = useState<CommercialPaymentStatus | ''>('');
  const [paymentMethodFilter, setPaymentMethodFilter] = useState<CommercialPaymentMethod | ''>('');
  const [selectedPaymentId, setSelectedPaymentId] = useState<string | null>(null);

  // "I Have Paid" Dialog State
  const [isPaymentDialogOpen, setIsPaymentDialogOpen] = useState(false);
  const [payAmount, setPayAmount] = useState('');
  const [payMethod, setPayMethod] = useState<CommercialPaymentMethod>('bank_transfer');
  const [payReference, setPayReference] = useState('');
  const [payNotes, setPayNotes] = useState('');
  const [payProofFile, setPayProofFile] = useState<File | null>(null);
  const [payIdempotencyKey, setPayIdempotencyKey] = useState<string>(() => generateIdempotencyKey());
  const [createdPaymentId, setCreatedPaymentId] = useState<string | null>(null);
  const [paySubmitError, setPaySubmitError] = useState<string | null>(null);
  const [payStage, setPayStage] = useState<'idle' | 'submitting_payment' | 'uploading_proof' | 'proof_failed'>('idle');

  // Single Payment Detail Proof State
  const [proofPreview, setProofPreview] = useState<{ paymentId: string; url: string; mimeType: string } | null>(null);
  const [proofError, setProofError] = useState<string | null>(null);
  const [proofLoading, setProofLoading] = useState(false);
  const proofUrlRef = useRef<string | null>(null);
  const proofRequestRef = useRef(0);
  const selectedPaymentRef = useRef<string | null>(null);

  // Existing Payment Proof Upload State (recovery / adding proof later)
  const [detailProofFile, setDetailProofFile] = useState<File | null>(null);
  const [detailProofUploading, setDetailProofUploading] = useState(false);
  const [detailProofError, setDetailProofError] = useState<string | null>(null);

  // Queries
  const overview = useQuery({
    queryKey: ['commercial-billing-overview', currentWorkspace.id],
    queryFn: commercialBillingApi.getOverview,
    enabled: Boolean(currentWorkspace.id),
  });

  const orders = useQuery({
    queryKey: ['commercial-billing-orders', currentWorkspace.id, ordersPage, orderSearch, sourceFilter, statusFilter],
    queryFn: () => commercialBillingApi.getOrders(ordersPage, { search: orderSearch, source: sourceFilter, billing_status: statusFilter }),
    enabled: Boolean(currentWorkspace.id) && (activeSubTab === 'orders' || Boolean(selectedOrderId)),
  });

  const statements = useQuery({
    queryKey: ['commercial-billing-statements', currentWorkspace.id, statementsPage, statementStatus, collectionStatus],
    queryFn: () => commercialBillingApi.getStatements(statementsPage, { status: statementStatus, collection_status: collectionStatus }),
    enabled: Boolean(currentWorkspace.id) && (activeSubTab === 'statements' || Boolean(selectedStatementId)),
  });

  const payments = useQuery({
    queryKey: ['commercial-billing-payments', currentWorkspace.id, paymentsPage, paymentStatusFilter, paymentMethodFilter],
    queryFn: () => commercialBillingApi.getPayments(paymentsPage, { status: paymentStatusFilter, payment_method: paymentMethodFilter }),
    enabled: Boolean(currentWorkspace.id) && (activeSubTab === 'payments' || Boolean(selectedPaymentId)),
  });

  const orderDetail = useQuery({
    queryKey: ['commercial-billing-order', currentWorkspace.id, selectedOrderId],
    queryFn: () => commercialBillingApi.getOrder(selectedOrderId as string),
    enabled: Boolean(selectedOrderId),
  });

  const statementDetail = useQuery({
    queryKey: ['commercial-billing-statement', currentWorkspace.id, selectedStatementId],
    queryFn: () => commercialBillingApi.getStatement(selectedStatementId as string),
    enabled: Boolean(selectedStatementId),
  });

  const paymentDetail = useQuery({
    queryKey: ['commercial-billing-payment', currentWorkspace.id, selectedPaymentId],
    queryFn: () => commercialBillingApi.getPayment(selectedPaymentId as string),
    enabled: Boolean(selectedPaymentId),
  });

  const receivingAccounts = useQuery({
    queryKey: ['commercial-billing-receiving-accounts', currentWorkspace.id],
    queryFn: commercialBillingApi.getReceivingAccounts,
    enabled: Boolean(currentWorkspace.id),
  });

  const reminders = useQuery({
    queryKey: ['commercial-billing-reminders', currentWorkspace.id],
    queryFn: commercialBillingApi.getReminders,
    enabled: Boolean(currentWorkspace.id),
  });

  // Proof Cleanup Helpers
  const clearProof = useCallback(() => {
    proofRequestRef.current += 1;
    if (proofUrlRef.current) {
      URL.revokeObjectURL(proofUrlRef.current);
      proofUrlRef.current = null;
    }
    setProofPreview(null);
    setProofError(null);
    setProofLoading(false);
  }, []);

  const selectPayment = useCallback((paymentId: string) => {
    selectedPaymentRef.current = paymentId;
    clearProof();
    setDetailProofFile(null);
    setDetailProofError(null);
    setSelectedPaymentId(paymentId);
  }, [clearProof]);

  const closePayment = useCallback(() => {
    selectedPaymentRef.current = null;
    clearProof();
    setDetailProofFile(null);
    setDetailProofError(null);
    setSelectedPaymentId(null);
  }, [clearProof]);

  useEffect(() => () => clearProof(), [clearProof]);

  const viewProof = async (paymentId: string, mimeType: string) => {
    if (proofLoading) return;
    const requestId = ++proofRequestRef.current;
    if (proofUrlRef.current) URL.revokeObjectURL(proofUrlRef.current);
    proofUrlRef.current = null;
    setProofPreview(null);
    setProofError(null);
    setProofLoading(true);

    try {
      const blob = await commercialBillingApi.getPaymentProofBlob(paymentId);
      if (requestId !== proofRequestRef.current || selectedPaymentRef.current !== paymentId) {
        return;
      }
      const url = URL.createObjectURL(blob);
      proofUrlRef.current = url;
      setProofPreview({ paymentId, url, mimeType });
    } catch (err: any) {
      if (requestId === proofRequestRef.current && selectedPaymentRef.current === paymentId) {
        setProofError(err?.message || 'Proof could not be loaded.');
      }
    } finally {
      if (requestId === proofRequestRef.current) {
        setProofLoading(false);
      }
    }
  };

  // Open "I Have Paid" modal
  const handleOpenPaymentDialog = () => {
    setPayAmount('');
    setPayMethod('bank_transfer');
    setPayReference('');
    setPayNotes('');
    setPayProofFile(null);
    setPayIdempotencyKey(generateIdempotencyKey());
    setCreatedPaymentId(null);
    setPaySubmitError(null);
    setPayStage('idle');
    setIsPaymentDialogOpen(true);
  };

  // Handle submit payment claim & optional proof
  const handleSubmitPaymentClaim = async () => {
    setPaySubmitError(null);

    // If we are recovering from a failed proof upload on an already submitted payment:
    if (payStage === 'proof_failed' && createdPaymentId && payProofFile) {
      setPayStage('uploading_proof');
      try {
        await commercialBillingApi.uploadPaymentProof(createdPaymentId, payProofFile);
        queryClient.invalidateQueries({ queryKey: ['commercial-billing-payments'] });
        queryClient.invalidateQueries({ queryKey: ['commercial-billing-payment', currentWorkspace.id, createdPaymentId] });
        queryClient.invalidateQueries({ queryKey: ['commercial-billing-reminders'] });
        setIsPaymentDialogOpen(false);
      } catch (err: any) {
        setPayStage('proof_failed');
        setPaySubmitError(err?.message || 'Proof upload failed. You can retry uploading the proof.');
      }
      return;
    }

    const amountMinor = decimalToMinor(payAmount);
    if (!amountMinor || amountMinor <= 0) {
      setPaySubmitError('Please enter a valid payment amount greater than zero (up to 2 decimal places).');
      return;
    }

    if (payProofFile && payProofFile.size > 10 * 1024 * 1024) {
      setPaySubmitError('Proof file size must not exceed 10 MB.');
      return;
    }

    const currency = overview.data?.current_week?.estimated_fee?.currency || overview.data?.estimated_charges?.currency || 'PKR';

    setPayStage('submitting_payment');
    let payment: CommercialPayment;

    try {
      payment = await commercialBillingApi.submitPayment({
        amount_minor: amountMinor,
        currency,
        payment_method: payMethod,
        external_reference: payReference.trim() || null,
        notes: payNotes.trim() || null,
        idempotency_key: payIdempotencyKey,
      });
      setCreatedPaymentId(payment.id);
      queryClient.invalidateQueries({ queryKey: ['commercial-billing-payments'] });
      queryClient.invalidateQueries({ queryKey: ['commercial-billing-overview'] });
      queryClient.invalidateQueries({ queryKey: ['commercial-billing-statements'] });
      queryClient.invalidateQueries({ queryKey: ['commercial-billing-reminders'] });
    } catch (err: any) {
      setPayStage('idle');
      setPaySubmitError(err?.message || 'Failed to submit payment claim. Please check your details and try again.');
      return;
    }

    // If proof file is selected, upload it to the created payment
    if (payProofFile) {
      setPayStage('uploading_proof');
      try {
        await commercialBillingApi.uploadPaymentProof(payment.id, payProofFile);
        queryClient.invalidateQueries({ queryKey: ['commercial-billing-payments'] });
        queryClient.invalidateQueries({ queryKey: ['commercial-billing-payment', currentWorkspace.id, payment.id] });
        queryClient.invalidateQueries({ queryKey: ['commercial-billing-reminders'] });
        setIsPaymentDialogOpen(false);
      } catch (err: any) {
        setPayStage('proof_failed');
        setPaySubmitError('Payment submitted successfully, but proof upload failed. Please click "Retry Proof Upload" below.');
      }
    } else {
      setIsPaymentDialogOpen(false);
    }
  };

  // Handle uploading proof to existing payment from detail drawer
  const handleUploadDetailProof = async (paymentId: string) => {
    if (!detailProofFile) return;
    if (detailProofFile.size > 10 * 1024 * 1024) {
      setDetailProofError('Proof file size must not exceed 10 MB.');
      return;
    }
    setDetailProofUploading(true);
    setDetailProofError(null);
    try {
      await commercialBillingApi.uploadPaymentProof(paymentId, detailProofFile);
      queryClient.invalidateQueries({ queryKey: ['commercial-billing-payments'] });
      queryClient.invalidateQueries({ queryKey: ['commercial-billing-payment', currentWorkspace.id, paymentId] });
      queryClient.invalidateQueries({ queryKey: ['commercial-billing-reminders'] });
      setDetailProofFile(null);
    } catch (err: any) {
      setDetailProofError(err?.message || 'Failed to upload proof.');
    } finally {
      setDetailProofUploading(false);
    }
  };

  if (overview.isLoading) {
    return (
      <div className="space-y-5" aria-label="Loading OrderPilot Billing">
        <div className="h-32 animate-pulse rounded-2xl bg-slate-100" />
        <div className="h-64 animate-pulse rounded-2xl bg-slate-100" />
      </div>
    );
  }

  if (overview.isError) {
    const status = overview.error instanceof ApiError ? overview.error.status : 500;
    return (
      <div className="rounded-2xl border border-red-200 bg-red-50 p-6 text-red-700">
        <div className="flex items-start gap-3">
          <AlertCircle className="h-5 w-5" />
          <div>
            <h2 className="font-bold">
              {status === 403 ? 'OrderPilot Billing is not available for this role.' : 'Unable to load OrderPilot Billing'}
            </h2>
            <p className="mt-1 text-sm">
              {status === 403 ? 'Ask a workspace owner or manager for access.' : 'Please try again in a moment.'}
            </p>
          </div>
        </div>
      </div>
    );
  }

  const summary = overview.data;
  if (!summary) return null;

  const currentWeek = summary.current_week;
  const receivables = summary.receivables;
  const hasOverdue = receivables?.overdue?.minor > 0;
  const isUpToDate = (receivables?.amount_due?.minor ?? 0) === 0;

  return (
    <div className="space-y-6" aria-label="OrderPilot Billing">
      {/* Header */}
      <header className="flex flex-col sm:flex-row sm:items-center justify-between gap-4 rounded-2xl border border-slate-200/80 bg-white p-5 sm:p-6 shadow-xs">
        <div>
          <div className="inline-flex items-center gap-2 px-2.5 py-1 rounded-md bg-emerald-50 text-emerald-700 text-xs font-semibold">
            <Receipt className="w-3.5 h-3.5" />
            <span>OrderPilot Commercial Billing</span>
          </div>
          <h1 className="mt-2 text-2xl font-bold tracking-tight text-slate-900">OrderPilot Billing</h1>
          <p className="mt-1 text-xs sm:text-sm text-slate-500">
            Pay-as-you-go commercial billing for your restaurant.
          </p>
        </div>

        <div className="flex items-center gap-2 self-start sm:self-auto">
          <Button
            onClick={handleOpenPaymentDialog}
            className="bg-[#16A34A] hover:bg-[#15803D] text-white font-semibold text-xs rounded-xl shadow-xs gap-1.5 px-4 py-2 h-10"
          >
            <Plus className="w-4 h-4" />
            <span>I Have Paid</span>
          </Button>
        </div>
      </header>

      {/* Main Tabs Navigation */}
      <Tabs value={activeSubTab} onValueChange={(val) => setActiveSubTab(val as any)} className="w-full space-y-6">
        <TabsList className="bg-slate-100/90 p-1 rounded-xl inline-flex gap-1 border border-slate-200/60 max-w-full overflow-x-auto">
          <TabsTrigger value="overview" onClick={() => setActiveSubTab('overview')}>Overview</TabsTrigger>
          <TabsTrigger value="orders" onClick={() => setActiveSubTab('orders')}>Orders</TabsTrigger>
          <TabsTrigger value="statements" onClick={() => setActiveSubTab('statements')}>Weekly Bills</TabsTrigger>
          <TabsTrigger value="payments" onClick={() => setActiveSubTab('payments')}>Payments</TabsTrigger>
        </TabsList>

        {/* 1. OVERVIEW TAB */}
        <TabsContent value="overview" className="space-y-6">
          {/* Billing Reminder Banner */}
          <BillingReminderBanner
            reminders={reminders.data}
            isLoading={reminders.isLoading}
            isError={reminders.isError}
            onViewStatements={() => setActiveSubTab('statements')}
            onOpenPayment={handleOpenPaymentDialog}
          />

          {/* 5-Second Hierarchy Primary Cards */}
          <div className="grid grid-cols-1 md:grid-cols-3 gap-4">
            {/* Card 1: Current Week Fee */}
            <Card className="rounded-2xl border border-slate-200/80 bg-white shadow-xs p-5 space-y-3">
              <div className="flex items-center justify-between">
                <span className="text-xs font-bold uppercase tracking-wider text-slate-500">Current Week Fee</span>
                <span className="p-2 rounded-lg bg-emerald-50 text-emerald-600">
                  <ShoppingBag className="w-4 h-4" />
                </span>
              </div>
              <div>
                <div className="text-2xl sm:text-3xl font-bold text-slate-900">
                  {currentWeek?.estimated_fee?.formatted || 'Rs. 0.00'}
                </div>
                <p className="text-xs text-slate-500 mt-1">Estimated so far · Not due yet</p>
              </div>
              <div className="pt-3 border-t border-slate-100 flex items-center justify-between text-xs text-slate-600">
                <span>{currentWeek?.billable_orders ?? 0} billable orders</span>
                <span className="font-semibold text-slate-800">{currentWeek?.billable_sales?.formatted || 'Rs. 0.00'} sales</span>
              </div>
            </Card>

            {/* Card 2: Amount Due */}
            <Card className={`rounded-2xl border bg-white shadow-xs p-5 space-y-3 ${isUpToDate ? 'border-emerald-200/80' : 'border-slate-200/80'}`}>
              <div className="flex items-center justify-between">
                <span className="text-xs font-bold uppercase tracking-wider text-slate-500">Amount Due</span>
                <span className={`p-2 rounded-lg ${isUpToDate ? 'bg-emerald-50 text-emerald-600' : 'bg-blue-50 text-blue-600'}`}>
                  <CircleDollarSign className="w-4 h-4" />
                </span>
              </div>
              <div>
                <div className="text-2xl sm:text-3xl font-bold text-slate-900">
                  {receivables?.amount_due?.formatted || 'Rs. 0.00'}
                </div>
                <p className="text-xs text-slate-500 mt-1">
                  {isUpToDate ? "You're up to date · Nothing due" : "Finalized weekly bills"}
                </p>
              </div>
              <div className="pt-3 border-t border-slate-100 flex items-center justify-between text-xs text-slate-600">
                <span>{receivables?.outstanding_bill_count ?? 0} outstanding bills</span>
                <span>
                  {receivables?.next_due_at
                    ? `Due ${new Date(receivables.next_due_at).toLocaleDateString()}`
                    : 'No due date'}
                </span>
              </div>
            </Card>

            {/* Card 3: Overdue */}
            <Card className={`rounded-2xl border bg-white shadow-xs p-5 space-y-3 ${hasOverdue ? 'border-amber-300 bg-amber-50/20' : 'border-slate-200/80'}`}>
              <div className="flex items-center justify-between">
                <span className="text-xs font-bold uppercase tracking-wider text-slate-500">Overdue</span>
                <span className={`p-2 rounded-lg ${hasOverdue ? 'bg-amber-100 text-amber-700' : 'bg-slate-50 text-slate-400'}`}>
                  <ShieldAlert className="w-4 h-4" />
                </span>
              </div>
              <div>
                <div className={`text-2xl sm:text-3xl font-bold ${hasOverdue ? 'text-amber-800' : 'text-slate-900'}`}>
                  {receivables?.overdue?.formatted || 'Rs. 0.00'}
                </div>
                <p className="text-xs text-slate-500 mt-1">Past payment due date</p>
              </div>
              <div className="pt-3 border-t border-slate-100 flex items-center justify-between text-xs text-slate-600">
                <span>{receivables?.overdue_bill_count ?? 0} overdue bills</span>
                {hasOverdue && <span className="font-semibold text-amber-700">Payment required</span>}
              </div>
            </Card>
          </div>

          {/* Pay OrderPilot Section */}
          <PayOrderPilotCard
            accounts={receivingAccounts.data}
            isLoading={receivingAccounts.isLoading}
            isError={receivingAccounts.isError}
          />

          {/* Pricing & Transparency Banner */}
          <section className="rounded-2xl border border-slate-200/80 bg-white p-5 sm:p-6 shadow-xs space-y-4">
            <div className="flex flex-col sm:flex-row sm:items-center justify-between gap-2">
              <h2 className="text-sm font-bold text-slate-900">Commercial Rate &amp; Fee Policy</h2>
              {summary.free_trial?.active ? (
                <div
                  data-testid="free-trial-badge"
                  className="inline-flex items-center gap-1.5 px-3 py-1 rounded-lg bg-emerald-50 border border-emerald-200 text-xs font-medium text-emerald-800"
                >
                  <span>Free Trial:</span>
                  <span className="font-bold text-emerald-900">
                    {summary.free_trial.days_remaining ?? 0} {summary.free_trial.days_remaining === 1 ? 'day' : 'days'} remaining
                  </span>
                </div>
              ) : (
                <div className="inline-flex items-center gap-1.5 px-3 py-1 rounded-lg bg-slate-50 border border-slate-200 text-xs font-medium text-slate-700">
                  <span>Current Fee Rate:</span>
                  <span className="font-bold text-slate-900">
                    {summary.current_fee_rate.configured ? (summary.current_fee_rate.percent || 'Configured') : 'Not configured'}
                  </span>
                </div>
              )}
            </div>
            <div className="rounded-xl border border-blue-100 bg-blue-50/60 p-4 text-xs sm:text-sm leading-relaxed text-slate-700">
              <span className="font-semibold text-slate-900">How OrderPilot pricing works: </span>
              {summary.pricing_explanation}
            </div>
          </section>
        </TabsContent>

        {/* 2. ORDERS TAB */}
        <TabsContent value="orders" className="space-y-6">
          <OrderBillingCard
            page={orders.data}
            rows={orders.data?.data ?? []}
            search={orderSearch}
            onSearch={(value) => {
              setOrdersPage(1);
              setOrderSearch(value);
            }}
            source={sourceFilter}
            onSource={(value) => {
              setOrdersPage(1);
              setSourceFilter(value);
            }}
            status={statusFilter}
            onStatus={(value) => {
              setOrdersPage(1);
              setStatusFilter(value);
            }}
            pageNumber={ordersPage}
            onPage={setOrdersPage}
            onSelect={(id) => {
              setSelectedOrderId(id);
            }}
          />
        </TabsContent>

        {/* 3. WEEKLY BILLS TAB */}
        <TabsContent value="statements" className="space-y-6">
          {selectedStatementId && statementDetail.data ? (
            <StatementDetail
              statement={statementDetail.data}
              onBack={() => setSelectedStatementId(null)}
              onSelectOrder={(id) => {
                setSelectedOrderId(id);
              }}
            />
          ) : (
            <StatementCard
              page={statements.data}
              pageNumber={statementsPage}
              onPage={setStatementsPage}
              status={statementStatus}
              onStatus={(value) => {
                setStatementsPage(1);
                setStatementStatus(value);
              }}
              collectionStatus={collectionStatus}
              onCollectionStatus={(value) => {
                setStatementsPage(1);
                setCollectionStatus(value);
              }}
              onSelect={(id) => {
                setSelectedStatementId(id);
              }}
            />
          )}
        </TabsContent>

        {/* 4. PAYMENTS TAB */}
        <TabsContent value="payments" className="space-y-6">
          <section className="rounded-2xl border border-slate-200/80 bg-white shadow-xs">
            <header className="border-b border-slate-100 p-5 sm:p-6 space-y-3">
              <div className="flex flex-wrap items-center justify-between gap-3">
                <div>
                  <h2 className="text-base font-bold text-slate-900">Payments</h2>
                  <p className="mt-0.5 text-xs text-slate-500">History of payments submitted for OrderPilot fees.</p>
                </div>
                <Button
                  onClick={handleOpenPaymentDialog}
                  className="bg-[#16A34A] hover:bg-[#15803D] text-white font-semibold text-xs rounded-xl shadow-xs gap-1.5 px-4 py-2"
                >
                  <Plus className="w-4 h-4" />
                  <span>I Have Paid</span>
                </Button>
              </div>

              {/* Explanatory Notice */}
              <div className="flex items-start gap-2.5 rounded-xl border border-amber-200 bg-amber-50/70 p-3 text-xs text-amber-900">
                <ShieldCheck className="w-4 h-4 shrink-0 text-amber-700 mt-0.5" />
                <div>
                  <span className="font-semibold">Verification Notice: </span>
                  Submitting a payment does NOT mark the bill as paid immediately. OrderPilot verifies the payment first.
                </div>
              </div>

              {/* Filters */}
              <div className="flex flex-wrap gap-2 pt-2">
                <select
                  aria-label="Filter payment status"
                  value={paymentStatusFilter}
                  onChange={(event) => {
                    setPaymentsPage(1);
                    setPaymentStatusFilter(event.target.value as CommercialPaymentStatus | '');
                  }}
                  className="h-10 rounded-xl border border-slate-200 bg-white px-3 text-xs outline-none focus:border-emerald-500"
                >
                  <option value="">All statuses</option>
                  <option value="pending_verification">Pending review</option>
                  <option value="verified">Verified</option>
                  <option value="rejected">Rejected</option>
                  <option value="reversed">Reversed</option>
                </select>

                <select
                  aria-label="Filter payment method"
                  value={paymentMethodFilter}
                  onChange={(event) => {
                    setPaymentsPage(1);
                    setPaymentMethodFilter(event.target.value as CommercialPaymentMethod | '');
                  }}
                  className="h-10 rounded-xl border border-slate-200 bg-white px-3 text-xs outline-none focus:border-emerald-500"
                >
                  <option value="">All methods</option>
                  {paymentMethods.map((m) => (
                    <option key={m.value} value={m.value}>
                      {m.label}
                    </option>
                  ))}
                </select>
              </div>
            </header>

            {/* Payments Table */}
            <div className="overflow-x-auto p-5 pt-0 sm:p-6 sm:pt-0">
              <table className="w-full min-w-[760px] text-left text-sm">
                <thead className="border-b border-slate-200 text-[11px] uppercase tracking-wide text-slate-400">
                  <tr>
                    {['Amount', 'Method', 'Reference', 'Submitted', 'Proof', 'Status', 'Action'].map((h) => (
                      <th key={h} className="px-3 py-3 font-semibold">
                        {h}
                      </th>
                    ))}
                  </tr>
                </thead>
                <tbody className="divide-y divide-slate-100">
                  {payments.isLoading ? (
                    <tr>
                      <td colSpan={7} className="px-3 py-8 text-center">
                        <Loader2 className="mx-auto h-5 w-5 animate-spin text-slate-400" />
                      </td>
                    </tr>
                  ) : payments.data?.data?.length ? (
                    payments.data.data.map((payment) => (
                      <tr key={payment.id} className="hover:bg-slate-50 transition-colors">
                        <td className="px-3 py-3.5 font-bold text-slate-900">{payment.amount.formatted}</td>
                        <td className="px-3 py-3.5 capitalize text-slate-700">
                          {payment.payment_method.replace('_', ' ')}
                        </td>
                        <td className="px-3 py-3.5 text-slate-600 font-mono text-xs">
                          {payment.external_reference || '—'}
                        </td>
                        <td className="px-3 py-3.5 text-xs text-slate-500">
                          {payment.submitted_at ? new Date(payment.submitted_at).toLocaleDateString() : '—'}
                        </td>
                        <td className="px-3 py-3.5 text-xs text-slate-600">
                          {payment.has_proof ? (
                            <span className="inline-flex items-center gap-1 text-emerald-700 font-medium">
                              <CheckCircle2 className="w-3.5 h-3.5" /> Proof attached
                            </span>
                          ) : (
                            <span className="text-slate-400">No proof</span>
                          )}
                        </td>
                        <td className="px-3 py-3.5">
                          <PaymentStatusBadge status={payment.status} />
                        </td>
                        <td className="px-3 py-3.5">
                          <Button
                            size="sm"
                            variant="outline"
                            onClick={() => selectPayment(payment.id)}
                            className="text-xs h-8 rounded-lg"
                          >
                            Details
                          </Button>
                        </td>
                      </tr>
                    ))
                  ) : (
                    <tr>
                      <td colSpan={7} className="px-3 py-10 text-center text-sm text-slate-500">
                        No payment records found.
                      </td>
                    </tr>
                  )}
                </tbody>
              </table>

              <Pager page={payments.data?.meta} pageNumber={paymentsPage} onPage={setPaymentsPage} />
            </div>
          </section>
        </TabsContent>
      </Tabs>

      {/* Order Detail Drawer */}
      {selectedOrderId && orderDetail.data && (
        <OrderDetail order={orderDetail.data} onClose={() => setSelectedOrderId(null)} />
      )}

      {/* Payment Detail Sheet */}
      <Sheet open={Boolean(selectedPaymentId)} onOpenChange={(open) => !open && closePayment()}>
        <SheetContent className="overflow-y-auto max-w-lg w-full">
          <SheetHeader>
            <SheetTitle>Payment Details</SheetTitle>
            <SheetDescription>OrderPilot commercial payment submission</SheetDescription>
          </SheetHeader>

          {paymentDetail.isLoading ? (
            <div className="py-12 flex justify-center">
              <Loader2 className="h-6 w-6 animate-spin text-slate-400" />
            </div>
          ) : paymentDetail.data ? (
            <div className="space-y-6 pt-5">
              <div className="p-4 rounded-2xl bg-slate-50 border border-slate-200/80 space-y-3">
                <div className="flex items-center justify-between">
                  <span className="text-xs text-slate-500 uppercase tracking-wider font-semibold">Submitted Amount</span>
                  <PaymentStatusBadge status={paymentDetail.data.status} />
                </div>
                <div className="text-2xl font-bold text-slate-900">{paymentDetail.data.amount.formatted}</div>
              </div>

              {/* Status Explanation Banner */}
              {paymentDetail.data.status === 'pending_verification' && (
                <div className="p-3.5 rounded-xl border border-amber-200 bg-amber-50 text-xs text-amber-900 flex items-start gap-2">
                  <Clock className="w-4 h-4 shrink-0 text-amber-700 mt-0.5" />
                  <div>
                    <span className="font-semibold">Pending Review: </span>
                    OrderPilot is checking this payment.
                  </div>
                </div>
              )}

              {paymentDetail.data.status === 'verified' && (
                <div className="p-3.5 rounded-xl border border-emerald-200 bg-emerald-50 text-xs text-emerald-900 flex items-start gap-2">
                  <CheckCircle2 className="w-4 h-4 shrink-0 text-emerald-700 mt-0.5" />
                  <div>
                    <span className="font-semibold">Verified: </span>
                    Verified on {paymentDetail.data.verified_at ? new Date(paymentDetail.data.verified_at).toLocaleString() : '—'}.
                  </div>
                </div>
              )}

              {paymentDetail.data.status === 'rejected' && (
                <div className="p-3.5 rounded-xl border border-rose-200 bg-rose-50 text-xs text-rose-900 space-y-1">
                  <div className="font-semibold">Payment Rejected</div>
                  <p className="text-rose-700">{paymentDetail.data.rejection_reason || 'No specific reason recorded.'}</p>
                </div>
              )}

              {paymentDetail.data.status === 'reversed' && (
                <div className="p-3.5 rounded-xl border border-slate-200 bg-slate-100 text-xs text-slate-800 space-y-1">
                  <div className="font-semibold">Verification Reversed</div>
                  <p className="text-slate-600">{paymentDetail.data.reversal_reason || 'No specific reason recorded.'}</p>
                  <p className="text-[11px] text-slate-500 pt-1">
                    The original bill allocation remains visible for audit history but no longer counts as payment.
                  </p>
                </div>
              )}

              {/* Payment Info Grid */}
              <div className="grid grid-cols-2 gap-3 text-sm">
                <DetailCard label="Payment Method" value={paymentDetail.data.payment_method.replace('_', ' ')} />
                <DetailCard label="Reference" value={paymentDetail.data.external_reference || '—'} />
                <DetailCard
                  label="Submitted"
                  value={paymentDetail.data.submitted_at ? new Date(paymentDetail.data.submitted_at).toLocaleString() : '—'}
                />
                <DetailCard label="Notes" value={paymentDetail.data.notes || 'None'} />
              </div>

              {/* Proof Section */}
              <section className="rounded-xl border border-slate-200 p-4 space-y-3">
                <h3 className="font-bold text-sm text-slate-900">Payment Proof</h3>
                {paymentDetail.data.has_proof ? (
                  <div className="space-y-3">
                    <div className="text-xs text-slate-500">
                      {paymentDetail.data.proof?.original_name || 'Proof file'} ·{' '}
                      {paymentDetail.data.proof?.file_size_bytes
                        ? `${Math.round(paymentDetail.data.proof.file_size_bytes / 1024)} KB`
                        : ''}
                    </div>
                    <Button
                      size="sm"
                      variant="outline"
                      onClick={() => viewProof(paymentDetail.data!.id, paymentDetail.data!.proof?.mime_type || 'image/png')}
                      disabled={proofLoading}
                      className="text-xs gap-1.5"
                    >
                      <Eye className="w-3.5 h-3.5" />
                      <span>{proofLoading ? 'Loading proof…' : 'View Proof'}</span>
                    </Button>

                    {proofError && <p className="text-xs text-rose-600">{proofError}</p>}

                    {proofPreview && proofPreview.paymentId === paymentDetail.data.id && (
                      <div className="mt-3 h-72 overflow-hidden rounded-xl border border-slate-200 bg-slate-50">
                        {proofPreview.mimeType === 'application/pdf' ? (
                          <iframe title="Payment proof preview" src={proofPreview.url} className="h-full w-full" />
                        ) : (
                          <img src={proofPreview.url} alt="Payment proof" className="h-full w-full object-contain" />
                        )}
                      </div>
                    )}
                    <p className="text-[11px] text-amber-700">Evidence only — confirmed by OrderPilot during verification.</p>
                  </div>
                ) : (
                  <div className="space-y-3">
                    <p className="text-xs text-slate-500">No proof was attached when submitted.</p>
                    {paymentDetail.data.status === 'pending_verification' && (
                      <div className="pt-2 border-t border-slate-100 space-y-2">
                        <label className="block text-xs font-semibold text-slate-700">Attach proof now:</label>
                        <input
                          type="file"
                          accept="image/jpeg,image/png,image/webp,application/pdf"
                          onChange={(e) => setDetailProofFile(e.target.files?.[0] || null)}
                          className="block w-full text-xs text-slate-500 file:mr-2 file:py-1 file:px-2.5 file:rounded-lg file:border-0 file:text-xs file:font-semibold file:bg-emerald-50 file:text-emerald-700 hover:file:bg-emerald-100"
                        />
                        {detailProofError && <p className="text-xs text-rose-600">{detailProofError}</p>}
                        {detailProofFile && (
                          <Button
                            size="sm"
                            disabled={detailProofUploading}
                            onClick={() => handleUploadDetailProof(paymentDetail.data!.id)}
                            className="bg-[#16A34A] hover:bg-[#15803D] text-white text-xs h-8"
                          >
                            {detailProofUploading ? 'Uploading…' : 'Upload Proof'}
                          </Button>
                        )}
                      </div>
                    )}
                  </div>
                )}
              </section>

              {/* Bill Allocations Section */}
              <section className="rounded-xl border border-slate-200 p-4 space-y-3">
                <h3 className="font-bold text-sm text-slate-900">Applied to Weekly Bills</h3>
                {paymentDetail.data.allocations?.length ? (
                  <div className="space-y-2">
                    {paymentDetail.data.allocations.map((alloc) => (
                      <div key={alloc.id} className="p-3 rounded-lg border border-slate-100 bg-slate-50 text-xs flex justify-between items-center">
                        <div>
                          <div className="font-bold text-slate-900">{alloc.statement_number || 'Weekly Bill'}</div>
                          <div className="text-slate-500 text-[11px]">
                            {alloc.created_at ? new Date(alloc.created_at).toLocaleDateString() : '—'}
                          </div>
                        </div>
                        <div className="font-semibold text-slate-900">{alloc.amount.formatted}</div>
                      </div>
                    ))}
                  </div>
                ) : (
                  <p className="text-xs text-slate-500">No weekly bills allocated yet.</p>
                )}
              </section>
            </div>
          ) : null}
        </SheetContent>
      </Sheet>

      {/* "I Have Paid" Dialog */}
      <Dialog open={isPaymentDialogOpen} onOpenChange={setIsPaymentDialogOpen}>
        <DialogContent className="max-w-md w-full">
          <DialogHeader>
            <DialogTitle>I Have Paid</DialogTitle>
            <DialogDescription>Submit a payment claim for OrderPilot commercial billing.</DialogDescription>
          </DialogHeader>

          <div className="space-y-4 py-2">
            {/* Destination Accounts */}
            <div className="rounded-xl border border-slate-200 bg-slate-50/80 p-3 space-y-2">
              <div className="text-xs font-bold text-slate-800">Pay to OrderPilot</div>
              {receivingAccounts.isLoading ? (
                <div className="py-2 flex justify-center">
                  <Loader2 className="w-4 h-4 animate-spin text-slate-400" />
                </div>
              ) : receivingAccounts.isError ? (
                <p className="text-[11px] text-amber-700">
                  Receiving accounts could not be loaded. If you already transferred funds, you can still submit your claim below.
                </p>
              ) : !receivingAccounts.data || receivingAccounts.data.length === 0 ? (
                <p className="text-[11px] text-slate-500">
                  Payment instructions are not available right now. Contact OrderPilot before sending a payment.
                </p>
              ) : (
                <div className="space-y-2 max-h-36 overflow-y-auto pr-1">
                  {receivingAccounts.data.map((acc) => (
                    <div key={acc.id} className="p-2 rounded-lg bg-white border border-slate-200/70 text-[11px] space-y-1">
                      <div className="flex items-center justify-between">
                        <span className="font-semibold text-slate-900">{acc.label}</span>
                        <span className="text-[10px] px-1.5 py-0.5 rounded bg-slate-100 text-slate-600 font-medium">
                          {formatAccountMethod(acc.method)}
                        </span>
                      </div>
                      <div className="text-slate-600 space-y-0.5">
                        {acc.account_title && <div>Title: <span className="font-medium text-slate-800">{acc.account_title}</span></div>}
                        {acc.account_number && (
                          <div className="flex items-center justify-between gap-1">
                            <span>Acc: <span className="font-mono text-slate-800">{acc.account_number}</span></span>
                            <CopyButton text={acc.account_number} label="account number" />
                          </div>
                        )}
                        {acc.iban && (
                          <div className="flex items-center justify-between gap-1">
                            <span>IBAN: <span className="font-mono text-slate-800">{acc.iban}</span></span>
                            <CopyButton text={acc.iban} label="IBAN" />
                          </div>
                        )}
                        {acc.raast_id && (
                          <div className="flex items-center justify-between gap-1">
                            <span>Raast: <span className="font-mono text-slate-800">{acc.raast_id}</span></span>
                            <CopyButton text={acc.raast_id} label="Raast ID" />
                          </div>
                        )}
                      </div>
                    </div>
                  ))}
                </div>
              )}
            </div>

            {/* Amount & Currency */}
            <div className="space-y-1.5">
              <label className="text-xs font-bold uppercase tracking-wider text-slate-600 block">
                Amount Paid <span className="text-rose-500">*</span>
              </label>
              <div className="flex gap-2">
                <Input
                  aria-label="Payment Amount"
                  type="text"
                  inputMode="decimal"
                  placeholder="e.g. 5000 or 5000.50"
                  value={payAmount}
                  onChange={(e) => setPayAmount(e.target.value)}
                  className="flex-1 rounded-xl"
                />
                <div className="px-3.5 flex items-center justify-center bg-slate-100 text-slate-700 font-bold text-xs rounded-xl border border-slate-200">
                  {overview.data?.current_week?.estimated_fee?.currency || 'PKR'}
                </div>
              </div>
            </div>

            {/* Payment Method */}
            <div className="space-y-1.5">
              <label className="text-xs font-bold uppercase tracking-wider text-slate-600 block">
                Payment Method <span className="text-rose-500">*</span>
              </label>
              <select
                aria-label="Payment Method"
                value={payMethod}
                onChange={(e) => setPayMethod(e.target.value as CommercialPaymentMethod)}
                className="w-full h-10 rounded-xl border border-slate-200 bg-white px-3 text-xs outline-none focus:border-emerald-500"
              >
                {paymentMethods.map((m) => (
                  <option key={m.value} value={m.value}>
                    {m.label}
                  </option>
                ))}
              </select>
            </div>

            {/* Transaction Reference */}
            <div className="space-y-1.5">
              <label className="text-xs font-bold uppercase tracking-wider text-slate-600 block">
                Transaction / Reference ID (Optional)
              </label>
              <Input
                aria-label="Transaction Reference"
                type="text"
                placeholder="Bank transfer ID, Raast trace, etc."
                value={payReference}
                onChange={(e) => setPayReference(e.target.value)}
                className="rounded-xl text-xs"
              />
            </div>

            {/* Proof Upload (Optional) */}
            <div className="space-y-1.5">
              <label className="text-xs font-bold uppercase tracking-wider text-slate-600 block">
                Payment Proof (Optional)
              </label>
              <input
                type="file"
                aria-label="Payment Proof File"
                accept="image/jpeg,image/png,image/webp,application/pdf"
                onChange={(e) => setPayProofFile(e.target.files?.[0] || null)}
                className="block w-full text-xs text-slate-500 file:mr-2 file:py-1.5 file:px-3 file:rounded-xl file:border-0 file:text-xs file:font-semibold file:bg-emerald-50 file:text-emerald-700 hover:file:bg-emerald-100"
              />
              <p className="text-[11px] text-slate-400">JPEG, PNG, WebP or PDF (Max 10 MB). Evidence only.</p>
            </div>

            {/* Notes */}
            <div className="space-y-1.5">
              <label className="text-xs font-bold uppercase tracking-wider text-slate-600 block">
                Notes (Optional)
              </label>
              <Input
                aria-label="Payment Notes"
                type="text"
                placeholder="Optional notes for the finance team"
                value={payNotes}
                onChange={(e) => setPayNotes(e.target.value)}
                className="rounded-xl text-xs"
              />
            </div>

            {/* Error & Warning */}
            {paySubmitError && (
              <div className="p-3 rounded-xl bg-rose-50 border border-rose-200 text-rose-700 text-xs flex items-start gap-2">
                <AlertCircle className="w-4 h-4 shrink-0 mt-0.5" />
                <span>{paySubmitError}</span>
              </div>
            )}

            <div className="p-3 rounded-xl bg-slate-50 border border-slate-200/80 text-[11px] text-slate-600 leading-relaxed">
              <span className="font-semibold text-slate-900">Important: </span>
              Submitting a payment does not mark your bill as paid immediately. OrderPilot verifies the transaction before updating your account balance.
            </div>
          </div>

          <DialogFooter className="gap-2">
            <Button
              variant="outline"
              onClick={() => setIsPaymentDialogOpen(false)}
              disabled={payStage === 'submitting_payment' || payStage === 'uploading_proof'}
              className="text-xs rounded-xl"
            >
              Cancel
            </Button>
            <Button
              onClick={handleSubmitPaymentClaim}
              disabled={payStage === 'submitting_payment' || payStage === 'uploading_proof'}
              className="bg-[#16A34A] hover:bg-[#15803D] text-white text-xs font-semibold rounded-xl"
            >
              {payStage === 'submitting_payment' ? (
                <>
                  <Loader2 className="w-3.5 h-3.5 animate-spin mr-1.5" />
                  Submitting Payment…
                </>
              ) : payStage === 'uploading_proof' ? (
                <>
                  <Loader2 className="w-3.5 h-3.5 animate-spin mr-1.5" />
                  Uploading Proof…
                </>
              ) : payStage === 'proof_failed' ? (
                'Retry Proof Upload'
              ) : (
                'Submit Payment Claim'
              )}
            </Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>
    </div>
  );
}

function PaymentStatusBadge({ status }: { status: CommercialPaymentStatus }) {
  const config = paymentStatusConfig[status] || { label: status, variant: 'secondary' };
  return <Badge variant={config.variant}>{config.label}</Badge>;
}

function OrderBillingCard({
  page,
  rows,
  search,
  onSearch,
  source,
  onSource,
  status,
  onStatus,
  pageNumber,
  onPage,
  onSelect,
}: {
  page?: { data: CommercialOrderRow[]; meta: { current_page: number; last_page: number; total: number } };
  rows: CommercialOrderRow[];
  search: string;
  onSearch: (value: string) => void;
  source: string;
  onSource: (value: string) => void;
  status: string;
  onStatus: (value: string) => void;
  pageNumber: number;
  onPage: (page: number) => void;
  onSelect: (id: string) => void;
}) {
  return (
    <section className="rounded-2xl border border-slate-200/80 bg-white shadow-xs">
      <header className="border-b border-slate-100 p-5 sm:p-6">
        <div className="flex flex-wrap items-start justify-between gap-3">
          <div>
            <h2 className="text-base font-bold text-slate-900">Order Billing History</h2>
            <p className="mt-1 text-xs text-slate-500">Real charged, excluded and pending entries from the commercial ledger.</p>
          </div>
          <span className="rounded-full bg-slate-100 px-2.5 py-1 text-[11px] font-semibold text-slate-500">
            {page?.meta.total ?? 0} total entries
          </span>
        </div>
        <div className="mt-4 grid gap-2 sm:grid-cols-[1.5fr_1fr_1fr]">
          <input
            aria-label="Search order number"
            value={search}
            onChange={(event) => onSearch(event.target.value)}
            placeholder="Search order number…"
            className="h-10 rounded-lg border border-slate-200 px-3 text-xs outline-none focus:border-emerald-500"
          />
          <select
            aria-label="Filter by source"
            value={source}
            onChange={(event) => onSource(event.target.value)}
            className="h-10 rounded-lg border border-slate-200 px-3 text-xs"
          >
            <option value="">All sources</option>
            <option value="whatsapp_ai">WhatsApp AI</option>
            <option value="web">Web UI</option>
            <option value="table_qr">Table QR</option>
            <option value="manual">Manual</option>
          </select>
          <select
            aria-label="Filter by billing status"
            value={status}
            onChange={(event) => onStatus(event.target.value)}
            className="h-10 rounded-lg border border-slate-200 px-3 text-xs"
          >
            <option value="">All statuses</option>
            <option value="charged">Charged</option>
            <option value="excluded">Excluded</option>
            <option value="pending">Pending</option>
          </select>
        </div>
      </header>
      <div className="overflow-x-auto p-5 pt-0 sm:p-6 sm:pt-0">
        <table className="w-full min-w-[760px] text-left text-sm">
          <thead className="border-b border-slate-200 text-[11px] uppercase tracking-wide text-slate-400">
            <tr>
              {['Order', 'Date', 'Source', 'Billable Sales', 'Rate', 'OrderPilot Fee', 'Billing Status'].map((label) => (
                <th key={label} className="px-3 py-3 font-semibold">
                  {label}
                </th>
              ))}
            </tr>
          </thead>
          <tbody className="divide-y divide-slate-100">
            {rows.length ? (
              rows.map((row) => (
                <tr key={row.id} className="cursor-pointer hover:bg-slate-50 transition-colors" onClick={() => onSelect(row.id)}>
                  <td className="px-3 py-3 font-semibold text-slate-900">{row.order_number}</td>
                  <td className="px-3 py-3 text-slate-500">{row.date ? new Date(row.date).toLocaleDateString() : '—'}</td>
                  <td className="px-3 py-3 text-slate-600">{row.source_label}</td>
                  <td className="px-3 py-3">{row.eligible_value.formatted}</td>
                  <td className="px-3 py-3 text-slate-600">{row.applied_rate?.percent || '—'}</td>
                  <td className="px-3 py-3 font-semibold text-slate-900">{row.fee.formatted}</td>
                  <td className="px-3 py-3">
                    <StatusBadge status={statusLabel[row.billing_status] || row.billing_status} tone={row.billing_status} />
                    {row.billing_status === 'excluded' && (
                      <div className="mt-1 text-[10px] text-slate-400">
                        {reasonLabel[row.exclusion_reason || ''] || 'Not chargeable'}
                      </div>
                    )}
                  </td>
                </tr>
              ))
            ) : (
              <tr>
                <td colSpan={7} className="px-3 py-10 text-center text-sm text-slate-500">
                  No matching billing activity.
                </td>
              </tr>
            )}
          </tbody>
        </table>
        <Pager page={page?.meta} pageNumber={pageNumber} onPage={onPage} />
      </div>
    </section>
  );
}

function StatementCard({
  page,
  pageNumber,
  onPage,
  status,
  onStatus,
  collectionStatus,
  onCollectionStatus,
  onSelect,
}: {
  page?: { data: CommercialStatementRow[]; meta: { current_page: number; last_page: number; total: number } };
  pageNumber: number;
  onPage: (page: number) => void;
  status: string;
  onStatus: (value: string) => void;
  collectionStatus: string;
  onCollectionStatus: (value: string) => void;
  onSelect: (id: string) => void;
}) {
  return (
    <section className="rounded-2xl border border-slate-200/80 bg-white shadow-xs">
      <header className="border-b border-slate-100 p-5 sm:p-6">
        <h2 className="text-base font-bold text-slate-900">Weekly Bills</h2>
        <p className="mt-1 text-xs text-slate-500">
          Finalized weekly bills show the amount due; open periods remain active estimates.
        </p>
        <div className="mt-4 flex flex-wrap gap-2">
          <select
            aria-label="Filter statement status"
            value={status}
            onChange={(event) => onStatus(event.target.value)}
            className="h-10 rounded-lg border border-slate-200 px-3 text-xs"
          >
            <option value="">All bill statuses</option>
            <option value="open">Open</option>
            <option value="finalized">Finalized</option>
          </select>
          <select
            aria-label="Filter collection status"
            value={collectionStatus}
            onChange={(event) => onCollectionStatus(event.target.value)}
            className="h-10 rounded-lg border border-slate-200 px-3 text-xs"
          >
            <option value="">All payment statuses</option>
            <option value="unpaid">Unpaid</option>
            <option value="partial">Partially paid</option>
            <option value="paid">Paid</option>
          </select>
        </div>
      </header>
      <div className="space-y-2 p-5 sm:p-6">
        {page?.data.length ? (
          page.data.map((statement) => (
            <button
              type="button"
              key={statement.id}
              onClick={() => onSelect(statement.id)}
              className="grid w-full grid-cols-1 gap-3 rounded-xl border border-slate-200 bg-slate-50/50 p-4 text-left transition hover:border-emerald-300 hover:bg-white md:grid-cols-[1.4fr_repeat(5,1fr)] md:items-center"
            >
              <div>
                <div className="font-semibold text-slate-900">{statement.statement_number}</div>
                <div className="text-xs text-slate-500">
                  {statement.period?.start ? new Date(statement.period.start).toLocaleDateString() : '—'} –{' '}
                  {statement.period?.end ? new Date(statement.period.end).toLocaleDateString() : '—'}
                </div>
                <div className="mt-1">
                  <StatusBadge status={statement.collection_status} />
                </div>
              </div>
              <Stat label="Billable Orders" value={String(statement.billable_orders)} />
              <Stat label="Billable Sales" value={statement.eligible_order_value.formatted} />
              <Stat label="OrderPilot Fee" value={statement.gross_fee.formatted} />
              <Stat
                label={statement.statement_status === 'finalized' ? 'Amount Due' : 'Estimated'}
                value={statement.final_payable.formatted}
              />
              <Stat label="Remaining" value={statement.outstanding.formatted} />
            </button>
          ))
        ) : (
          <div className="rounded-xl bg-slate-50 p-6 text-center text-sm text-slate-500">
            No weekly bills match these filters.
          </div>
        )}
        <Pager page={page?.meta} pageNumber={pageNumber} onPage={onPage} />
      </div>
    </section>
  );
}

function StatusBadge({ status, tone = '' }: { status: string; tone?: string }) {
  const style =
    tone === 'charged' || status === 'paid' || status === 'recorded'
      ? 'bg-emerald-50 text-emerald-700'
      : tone === 'pending' || status === 'partial' || status === 'partially_paid'
      ? 'bg-amber-50 text-amber-700'
      : 'bg-slate-100 text-slate-600';
  return <span className={`inline-flex rounded-full px-2.5 py-0.5 text-[10px] font-semibold ${style}`}>{status}</span>;
}

function Stat({ label, value }: { label: string; value: string }) {
  return (
    <div>
      <div className="text-[10px] uppercase tracking-wide text-slate-400">{label}</div>
      <div className="mt-1 text-sm font-semibold text-slate-800">{value}</div>
    </div>
  );
}

function Pager({
  page,
  pageNumber,
  onPage,
}: {
  page?: { current_page: number; last_page: number; total: number };
  pageNumber: number;
  onPage: (page: number) => void;
}) {
  if (!page || page.total === 0) return null;
  return (
    <div className="mt-4 flex items-center justify-between text-xs text-slate-500">
      <span>
        Page {page.current_page} of {page.last_page}
      </span>
      <div className="flex gap-2">
        <button
          disabled={pageNumber <= 1}
          onClick={() => onPage(pageNumber - 1)}
          className="rounded-lg border border-slate-200 px-3 py-1.5 disabled:opacity-40 hover:bg-slate-50 transition-colors"
        >
          Previous
        </button>
        <button
          disabled={pageNumber >= page.last_page}
          onClick={() => onPage(pageNumber + 1)}
          className="rounded-lg border border-slate-200 px-3 py-1.5 disabled:opacity-40 hover:bg-slate-50 transition-colors"
        >
          Next
        </button>
      </div>
    </div>
  );
}

function OrderDetail({ order, onClose }: { order: CommercialOrderRow; onClose: () => void }) {
  return (
    <div className="fixed inset-0 z-40">
      <button aria-label="Close order details" className="absolute inset-0 bg-slate-950/25" onClick={onClose} />
      <aside className="absolute right-0 top-0 h-full w-full max-w-xl overflow-y-auto border-l border-slate-200 bg-white p-5 shadow-2xl sm:p-7">
        <div className="flex items-start justify-between border-b border-slate-200 pb-5">
          <div>
            <p className="text-xs font-semibold uppercase tracking-wider text-emerald-600">Commercial order</p>
            <h2 className="mt-1 text-xl font-bold text-slate-900">Order {order.order_number}</h2>
            <p className="mt-1 text-xs text-slate-500">Read-only ledger and order snapshot</p>
          </div>
          <button aria-label="Close" onClick={onClose} className="rounded-lg p-2 text-slate-400 hover:bg-slate-100">
            <X className="h-5 w-5" />
          </button>
        </div>
        <div className="mt-5 grid grid-cols-2 gap-3">
          <DetailCard label="Billing status" value={statusLabel[order.billing_status] || order.billing_status} />
          <DetailCard label="Source" value={order.source_label} />
        </div>
        <section className="mt-5 rounded-xl border border-slate-200 p-4">
          <h3 className="font-semibold text-slate-900">Order information</h3>
          <div className="mt-3 space-y-2 text-sm">
            <Detail label="Customer" value={order.order?.customer_name || '—'} />
            <Detail label="Completed" value={order.order?.completed_at ? new Date(order.order.completed_at).toLocaleString() : '—'} />
            <Detail label="Order value" value={order.order?.total?.formatted || '—'} />
          </div>
        </section>
        <section className="mt-4 rounded-xl border border-blue-100 bg-blue-50/50 p-4">
          <h3 className="font-semibold text-slate-900">Billing calculation</h3>
          <div className="mt-3 space-y-2 text-sm">
            <Detail label="Billable sales" value={order.eligible_value.formatted} />
            <Detail label="Applied historical rate" value={order.applied_rate?.percent || 'Not configured'} />
            <Detail label="OrderPilot fee" value={order.fee.formatted} />
            {order.exclusion_reason && (
              <Detail label="Exclusion reason" value={reasonLabel[order.exclusion_reason] || order.exclusion_reason} />
            )}
          </div>
        </section>
        <section className="mt-4 rounded-xl border border-slate-200 p-4">
          <h3 className="font-semibold text-slate-900">Items snapshot</h3>
          <div className="mt-3 space-y-2 text-sm text-slate-600">
            {order.order?.items?.length ? (
              order.order.items.map((item, index) => (
                <div key={`${item.name}-${index}`} className="border-b border-slate-100 pb-2">
                  {item.quantity} × {item.name}
                  {item.variant ? ` · ${item.variant}` : ''}
                </div>
              ))
            ) : (
              <span>No item snapshot available.</span>
            )}
          </div>
        </section>
      </aside>
    </div>
  );
}

function DetailCard({ label, value }: { label: string; value: string }) {
  return (
    <div className="rounded-xl bg-slate-50 p-3">
      <div className="text-[10px] uppercase text-slate-400 font-semibold">{label}</div>
      <div className="mt-1 font-semibold text-slate-900 capitalize">{value}</div>
    </div>
  );
}

function Detail({ label, value }: { label: string; value: string }) {
  return (
    <div className="flex justify-between gap-4 border-b border-slate-100 pb-2">
      <span className="text-slate-500">{label}</span>
      <span className="text-right font-semibold text-slate-900">{value}</span>
    </div>
  );
}

function StatementDetail({
  statement,
  onBack,
  onSelectOrder,
}: {
  statement: CommercialStatementRow;
  onBack: () => void;
  onSelectOrder: (id: string) => void;
}) {
  const [downloadingPdf, setDownloadingPdf] = useState(false);
  const [pdfError, setPdfError] = useState<string | null>(null);

  const handleDownloadPdf = async () => {
    setPdfError(null);
    setDownloadingPdf(true);
    try {
      const blob = await commercialBillingApi.getStatementPdfBlob(statement.id);
      const sanitizedNumber = (statement.statement_number || statement.id).replace(/[^a-zA-Z0-9._-]/g, '_');
      const filename = `OrderPilot-Weekly-Bill-${sanitizedNumber}.pdf`;
      const url = URL.createObjectURL(blob);
      const link = document.createElement('a');
      link.href = url;
      link.download = filename;
      document.body.appendChild(link);
      link.click();
      document.body.removeChild(link);
      URL.revokeObjectURL(url);
    } catch (err: any) {
      setPdfError('Weekly Bill PDF could not be downloaded. Please try again.');
    } finally {
      setDownloadingPdf(false);
    }
  };

  const verifiedAllocations = (statement.payment_allocations || []).filter(
    (alloc) => alloc.payment_status === 'verified',
  );
  const reversedAllocations = (statement.payment_allocations || []).filter(
    (alloc) => alloc.payment_status === 'reversed',
  );

  const metrics = [
    ['Billable Orders', String(statement.billable_orders)],
    ['Billable Sales', statement.eligible_order_value.formatted],
    ['OrderPilot Fee', statement.gross_fee.formatted],
    ['Adjustments', statement.adjustments.formatted],
    ['Amount Due', statement.final_payable.formatted],
    ['Collected', statement.settled.formatted],
    ['Remaining', statement.outstanding.formatted],
  ];

  return (
    <section className="rounded-2xl border border-slate-200/80 bg-white p-5 shadow-xs sm:p-6 space-y-6">
      <div className="flex items-center justify-between gap-3 border-b border-slate-100 pb-4 flex-wrap">
        <div className="flex items-center gap-3">
          <button type="button" onClick={onBack} className="rounded-lg border border-slate-200 p-2 hover:bg-slate-50">
            <ArrowLeft className="h-4 w-4 text-slate-600" />
          </button>
          <div>
            <h2 className="font-bold text-slate-900">Weekly Bill {statement.statement_number}</h2>
            <p className="text-xs text-slate-500">
              {statement.statement_status === 'finalized' ? 'Finalized weekly bill' : 'Open estimate'} ·{' '}
              {statement.collection_status}
            </p>
          </div>
        </div>

        {/* PDF Download Section */}
        {statement.statement_status === 'finalized' && statement.pdf && (
          <div className="flex flex-col items-end gap-1">
            {statement.pdf.available ? (
              <Button
                size="sm"
                onClick={handleDownloadPdf}
                disabled={downloadingPdf}
                className="bg-slate-900 hover:bg-slate-800 text-white text-xs gap-1.5 h-9 rounded-xl"
              >
                {downloadingPdf ? (
                  <>
                    <Loader2 className="w-3.5 h-3.5 animate-spin" />
                    <span>Preparing PDF…</span>
                  </>
                ) : (
                  <>
                    <Download className="w-3.5 h-3.5" />
                    <span>Download Weekly Bill PDF</span>
                  </>
                )}
              </Button>
            ) : statement.pdf.status === 'queued' || statement.pdf.status === 'generating' ? (
              <Button size="sm" disabled variant="outline" className="text-xs gap-1.5 h-9 rounded-xl text-slate-500">
                <Loader2 className="w-3.5 h-3.5 animate-spin" />
                <span>PDF is being prepared</span>
              </Button>
            ) : statement.pdf.status === 'failed' ? (
              <span className="text-xs text-rose-600 font-medium">PDF is currently unavailable</span>
            ) : null}
            {pdfError && <span className="text-xs text-rose-600">{pdfError}</span>}
          </div>
        )}
      </div>

      <div className="grid grid-cols-2 gap-3 md:grid-cols-4">
        {metrics.map(([label, value]) => (
          <div key={label} className="rounded-xl bg-slate-50 p-3">
            <div className="text-[10px] uppercase tracking-wide text-slate-400 font-semibold">{label}</div>
            <div className="mt-1 text-sm font-semibold text-slate-900">{value}</div>
          </div>
        ))}
      </div>

      {/* Verified Payments Received */}
      {verifiedAllocations.length > 0 && (
        <div className="rounded-xl border border-emerald-200 bg-emerald-50/40 p-4 space-y-3">
          <h3 className="font-bold text-sm text-emerald-900 flex items-center gap-2">
            <CheckCircle2 className="w-4 h-4 text-emerald-700" />
            <span>Payments received</span>
          </h3>
          <div className="space-y-2">
            {verifiedAllocations.map((alloc) => (
              <div
                key={alloc.id}
                className="flex items-center justify-between p-3 rounded-lg border border-emerald-100 bg-white text-xs"
              >
                <div>
                  <div className="font-semibold text-slate-900">
                    Payment allocation · {alloc.payment_method ? alloc.payment_method.replace('_', ' ') : 'Payment'}
                  </div>
                  <div className="text-slate-500 text-[11px] mt-0.5">
                    {alloc.verified_at
                      ? `Verified ${new Date(alloc.verified_at).toLocaleDateString()}`
                      : alloc.created_at
                      ? `Recorded ${new Date(alloc.created_at).toLocaleDateString()}`
                      : '—'}
                    {alloc.external_reference ? ` · Ref: ${alloc.external_reference}` : ''}
                  </div>
                </div>
                <div className="font-bold text-slate-900 text-sm">{alloc.amount.formatted}</div>
              </div>
            ))}
          </div>
        </div>
      )}

      {/* Payment History / Reversed Allocations */}
      {reversedAllocations.length > 0 && (
        <div className="rounded-xl border border-slate-200 bg-slate-50/60 p-4 space-y-3">
          <h3 className="font-bold text-sm text-slate-800 flex items-center gap-2">
            <History className="w-4 h-4 text-slate-500" />
            <span>Payment history</span>
          </h3>
          <div className="space-y-2">
            {reversedAllocations.map((alloc) => (
              <div
                key={alloc.id}
                className="flex items-center justify-between p-3 rounded-lg border border-slate-200 bg-white text-xs"
              >
                <div>
                  <div className="flex items-center gap-2">
                    <span className="font-semibold text-slate-900">
                      Payment allocation · {alloc.payment_method ? alloc.payment_method.replace('_', ' ') : 'Payment'}
                    </span>
                    <Badge variant="outline" className="text-[10px] uppercase font-semibold bg-slate-100 text-slate-700 border-slate-300">
                      Reversed
                    </Badge>
                  </div>
                  <div className="text-slate-500 text-[11px] mt-0.5">
                    {alloc.created_at
                      ? `Recorded ${new Date(alloc.created_at).toLocaleDateString()}`
                      : '—'}
                    {alloc.external_reference ? ` · Ref: ${alloc.external_reference}` : ''}
                  </div>
                </div>
                <div className="font-bold text-slate-700 text-sm">{alloc.amount.formatted}</div>
              </div>
            ))}
          </div>
        </div>
      )}

      {/* Payment Instructions for This Bill (Finalized bills use immutable snapshot) */}
      {statement.statement_status === 'finalized' && (
        <section className="rounded-xl border border-slate-200 p-4 space-y-3">
          <div>
            <h3 className="font-bold text-sm text-slate-900">Payment Instructions for This Bill</h3>
            <p className="text-[11px] text-slate-500 mt-0.5">
              These payment details were captured when this weekly bill was finalized.
            </p>
          </div>

          {statement.receiving_accounts_snapshot && statement.receiving_accounts_snapshot.length > 0 ? (
            <div className="grid grid-cols-1 md:grid-cols-2 gap-3 pt-1">
              {statement.receiving_accounts_snapshot.map((account, index) => (
                <ReceivingAccountItem
                  key={`snapshot-${account.provider_name || account.method}-${account.account_number || account.iban || account.raast_id || index}-${index}`}
                  account={account}
                />
              ))}
            </div>
          ) : (
            <div className="rounded-lg bg-slate-50 p-3 text-xs text-slate-500">
              No payment instructions were captured for this bill.
            </div>
          )}
        </section>
      )}

      {/* Included Orders */}
      <div>
        <h3 className="mb-2 font-semibold text-slate-900">Included commercial orders</h3>
        {statement.included_orders?.length ? (
          <div className="space-y-2">
            {statement.included_orders.map((order) => (
              <button
                type="button"
                key={order.id}
                onClick={() => onSelectOrder(order.id)}
                className="flex w-full items-center justify-between rounded-xl border border-slate-200 p-3 text-left text-sm hover:bg-slate-50 transition-colors"
              >
                <span className="font-semibold text-slate-900">{order.order_number}</span>
                <span className="text-slate-700 font-medium">{order.fee.formatted}</span>
              </button>
            ))}
          </div>
        ) : (
          <div className="rounded-xl bg-slate-50 p-4 text-sm text-slate-500">No included orders in this statement.</div>
        )}
      </div>
    </section>
  );
}

function formatAccountMethod(method: string): string {
  switch (method) {
    case 'bank_transfer':
      return 'Bank Transfer';
    case 'raast':
      return 'Raast';
    case 'easypaisa':
      return 'EasyPaisa';
    case 'jazzcash':
      return 'JazzCash';
    default:
      return method.replace(/_/g, ' ').replace(/\b\w/g, (c) => c.toUpperCase());
  }
}

function CopyButton({ text, label }: { text: string; label?: string }) {
  const [copied, setCopied] = useState(false);

  const handleCopy = async (e: React.MouseEvent) => {
    e.stopPropagation();
    try {
      await navigator.clipboard.writeText(text);
      setCopied(true);
      setTimeout(() => setCopied(false), 2000);
    } catch {
      // Ignore clipboard write failures
    }
  };

  return (
    <button
      type="button"
      onClick={handleCopy}
      aria-label={label ? `Copy ${label}` : 'Copy to clipboard'}
      className="inline-flex items-center gap-1 text-[11px] font-medium text-slate-500 hover:text-slate-800 transition-colors px-1.5 py-0.5 rounded bg-slate-100 hover:bg-slate-200"
    >
      {copied ? <Check className="w-3 h-3 text-emerald-600" /> : <Copy className="w-3 h-3" />}
      <span>{copied ? 'Copied' : 'Copy'}</span>
    </button>
  );
}

function ReceivingAccountItem({
  account,
}: {
  account: CommercialReceivingAccount | CommercialReceivingAccountSnapshot;
}) {
  return (
    <div className="rounded-xl border border-slate-200/90 bg-slate-50/50 p-4 space-y-2.5 text-xs">
      <div className="flex items-start justify-between gap-2 border-b border-slate-200/60 pb-2.5">
        <div>
          <div className="font-bold text-slate-900 text-sm">{account.label}</div>
          {account.provider_name && (
            <div className="text-slate-500 text-[11px] font-medium">{account.provider_name}</div>
          )}
        </div>
        <Badge variant="secondary" className="text-[10px] uppercase font-semibold">
          {formatAccountMethod(account.method)}
        </Badge>
      </div>

      <div className="space-y-1.5 text-slate-700">
        {account.account_title && (
          <div className="flex justify-between items-center py-0.5">
            <span className="text-slate-500">Account Title:</span>
            <span className="font-semibold text-slate-900">{account.account_title}</span>
          </div>
        )}

        {account.account_number && (
          <div className="flex justify-between items-center py-0.5">
            <span className="text-slate-500">Account Number:</span>
            <div className="flex items-center gap-1.5">
              <span className="font-mono font-semibold text-slate-900">{account.account_number}</span>
              <CopyButton text={account.account_number} label="account number" />
            </div>
          </div>
        )}

        {account.iban && (
          <div className="flex justify-between items-center py-0.5">
            <span className="text-slate-500">IBAN:</span>
            <div className="flex items-center gap-1.5">
              <span className="font-mono font-semibold text-slate-900">{account.iban}</span>
              <CopyButton text={account.iban} label="IBAN" />
            </div>
          </div>
        )}

        {account.raast_id && (
          <div className="flex justify-between items-center py-0.5">
            <span className="text-slate-500">Raast ID:</span>
            <div className="flex items-center gap-1.5">
              <span className="font-mono font-semibold text-slate-900">{account.raast_id}</span>
              <CopyButton text={account.raast_id} label="Raast ID" />
            </div>
          </div>
        )}
      </div>

      {account.instructions && (
        <div className="pt-2 border-t border-slate-200/60 text-[11px] text-slate-500 leading-relaxed">
          {account.instructions}
        </div>
      )}
    </div>
  );
}

function PayOrderPilotCard({
  accounts,
  isLoading,
  isError,
}: {
  accounts?: CommercialReceivingAccount[];
  isLoading: boolean;
  isError: boolean;
}) {
  return (
    <section className="rounded-2xl border border-slate-200/80 bg-white p-5 sm:p-6 shadow-xs space-y-4">
      <div className="flex items-center justify-between">
        <div>
          <h2 className="text-sm font-bold text-slate-900">Pay OrderPilot</h2>
          <p className="text-xs text-slate-500 mt-0.5">
            Official receiving accounts for manual and instant commercial fee transfers.
          </p>
        </div>
      </div>

      {isLoading ? (
        <div className="p-6 flex justify-center">
          <Loader2 className="w-5 h-5 animate-spin text-slate-400" />
        </div>
      ) : isError ? (
        <div className="p-4 rounded-xl border border-rose-200 bg-rose-50 text-xs text-rose-700">
          Payment instructions are temporarily unavailable.
        </div>
      ) : !accounts || accounts.length === 0 ? (
        <div className="p-4 rounded-xl border border-slate-200 bg-slate-50 text-xs text-slate-600">
          Payment instructions are not available right now. Contact OrderPilot before sending a payment.
        </div>
      ) : (
        <div className="grid grid-cols-1 md:grid-cols-2 gap-4">
          {accounts.map((account) => (
            <ReceivingAccountItem key={account.id} account={account} />
          ))}
        </div>
      )}
    </section>
  );
}

function BillingReminderBanner({
  reminders,
  isLoading,
  isError,
  onViewStatements,
  onOpenPayment,
}: {
  reminders?: CommercialReminderState;
  isLoading: boolean;
  isError: boolean;
  onViewStatements: () => void;
  onOpenPayment: () => void;
}) {
  if (isLoading) return null;

  if (isError) {
    return (
      <div className="rounded-xl border border-slate-200 bg-slate-50 p-4 text-xs text-slate-600 flex items-center gap-2.5">
        <Info className="w-4 h-4 text-slate-400 shrink-0" />
        <span>Billing reminder status is temporarily unavailable.</span>
      </div>
    );
  }

  if (!reminders) return null;

  const { state, latest_event, outstanding, pending_verification, currencies } = reminders;

  if (state === 'clear') {
    return (
      <div className="rounded-xl border border-emerald-200 bg-emerald-50/60 p-4 text-xs text-emerald-800 flex items-center justify-between gap-3">
        <div className="flex items-center gap-2.5">
          <CheckCircle2 className="w-4.5 h-4.5 text-emerald-600 shrink-0" />
          <span className="font-medium">Your OrderPilot billing account is up to date.</span>
        </div>
      </div>
    );
  }

  if (state === 'payment_awaiting_verification') {
    return (
      <div className="rounded-xl border border-blue-200 bg-blue-50/70 p-4 text-xs text-blue-900 space-y-1">
        <div className="flex items-center gap-2 font-bold text-sm text-blue-950">
          <Clock className="w-4 h-4 text-blue-600 shrink-0" />
          <span>Payment submitted — awaiting verification</span>
        </div>
        <p className="text-blue-800 pl-6 leading-relaxed">
          OrderPilot has received a payment claim. Outstanding balance remains unchanged until verification completes.
        </p>
      </div>
    );
  }

  if (state === 'payment_partially_submitted') {
    return (
      <div className="rounded-xl border border-amber-200 bg-amber-50/70 p-4 text-xs text-amber-900 space-y-2">
        <div className="flex items-center justify-between gap-3 flex-wrap">
          <div className="flex items-center gap-2 font-bold text-sm text-amber-950">
            <Clock className="w-4 h-4 text-amber-600 shrink-0" />
            <span>Payment partially submitted</span>
          </div>
          <div className="flex items-center gap-2">
            <Button
              size="sm"
              variant="outline"
              onClick={onViewStatements}
              className="text-xs h-7 rounded-lg bg-white border-amber-200 text-amber-900 hover:bg-amber-50"
            >
              View Weekly Bills
            </Button>
            <Button
              size="sm"
              onClick={onOpenPayment}
              className="text-xs h-7 rounded-lg bg-[#16A34A] hover:bg-[#15803D] text-white"
            >
              I Have Paid
            </Button>
          </div>
        </div>
        <p className="text-amber-800 leading-relaxed">
          Part of your balance has been submitted for verification. The remaining balance still requires attention.
        </p>
        {currencies && currencies.length > 0 && (
          <div className="flex flex-wrap gap-2 pt-1">
            {currencies.map((c) => (
              <span key={c.currency} className="px-2 py-1 rounded bg-amber-100/80 text-[11px] font-medium text-amber-900">
                {c.currency}: Outstanding {c.outstanding.amount_minor !== null ? (c.outstanding.amount_minor / 100).toFixed(2) : '—'} · Pending {c.pending_verification.amount_minor !== null ? (c.pending_verification.amount_minor / 100).toFixed(2) : '—'}
              </span>
            ))}
          </div>
        )}
      </div>
    );
  }

  if (state === 'action_required') {
    const title = latest_event?.title || 'Action Required on Weekly Bill';
    const message = latest_event?.message || 'You have outstanding weekly bills requiring payment.';

    return (
      <div className="rounded-xl border border-amber-300 bg-amber-50 p-4 text-xs text-amber-950 space-y-2.5">
        <div className="flex items-center justify-between gap-3 flex-wrap">
          <div className="flex items-center gap-2 font-bold text-sm text-amber-950">
            <ShieldAlert className="w-4.5 h-4.5 text-amber-700 shrink-0" />
            <span>{title}</span>
          </div>
          <div className="flex items-center gap-2">
            <Button
              size="sm"
              variant="outline"
              onClick={onViewStatements}
              className="text-xs h-8 rounded-lg bg-white border-amber-200 text-amber-900 hover:bg-amber-50"
            >
              View Weekly Bills
            </Button>
            <Button
              size="sm"
              onClick={onOpenPayment}
              className="text-xs h-8 rounded-lg bg-[#16A34A] hover:bg-[#15803D] text-white"
            >
              I Have Paid
            </Button>
          </div>
        </div>
        <p className="text-amber-900 leading-relaxed">{message}</p>
        {currencies && currencies.length > 0 && !latest_event && (
          <div className="flex flex-wrap gap-2 pt-1">
            {currencies.map((c) => (
              <span key={c.currency} className="px-2 py-1 rounded bg-amber-100 text-[11px] font-medium text-amber-900">
                {c.currency}: Outstanding {c.outstanding.amount_minor !== null ? (c.outstanding.amount_minor / 100).toFixed(2) : '—'}
              </span>
            ))}
          </div>
        )}
      </div>
    );
  }

  return null;
}
