import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { useInRouterContext, useSearchParams } from 'react-router-dom';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { Eye, Layers, Loader2, Search, ShieldCheck } from 'lucide-react';
import { toast } from 'sonner';
import { Badge } from '../../../components/ui/badge';
import { Button } from '../../../components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '../../../components/ui/dialog';
import { Input } from '../../../components/ui/input';
import { Sheet, SheetContent, SheetDescription, SheetHeader, SheetTitle } from '../../../components/ui/sheet';
import {
  commercialBillingAdminApi,
  type CommercialPayment,
  type CommercialPaymentMethod,
  type CommercialPaymentStatus,
  type Statement,
} from '../api/commercialBillingAdminApi';
import {
  subscriptionBillingAdminApi,
  type SubscriptionInvoice,
  type SubscriptionPayment,
  type SubscriptionPaymentMethod,
  type SubscriptionPaymentStatus,
} from '../api/subscriptionBillingAdminApi';
import { unifiedFinanceAdminApi } from '../api/unifiedFinanceAdminApi';

const statuses: Array<[CommercialPaymentStatus, string]> = [
  ['pending_verification', 'Needs checking'],
  ['verified', 'Verified'],
  ['rejected', 'Rejected'],
  ['reversed', 'Reversed'],
];

export type AllocationValidation = {
  allocations: Array<{ statement_id: string; amount_minor: number }>;
  errors: Record<string, string>;
  isValid: boolean;
  totalMinor: number;
};

type MonthlyCandidate = SubscriptionInvoice & { business_id: string };
export type MonthlyAllocationValidation = {
  allocations: Array<{ invoice_id: string; amount_minor: number }>;
  errors: Record<string, string>;
  totalMinor: number;
  isValid: boolean;
};

const money = (value: { formatted: string }) => value.formatted;
const formatMoneyMinor = (minor: number, currency = 'PKR') =>
  `${currency.toUpperCase()} ${new Intl.NumberFormat('en-PK', {
    minimumFractionDigits: minor % 100 ? 2 : 0,
    maximumFractionDigits: 2,
  }).format(minor / 100)}`;
const date = (value: string | null) => (value ? new Date(value).toLocaleString() : '—');
const statusLabel = (value: CommercialPaymentStatus) => statuses.find(([key]) => key === value)?.[1] || value;

/** Converts a non-negative decimal currency string to an exact integer minor value. */
export function decimalToMinor(value: string): number | null {
  const normalized = value.trim();
  if (!/^\d+(?:\.\d{1,2})?$/.test(normalized)) return null;
  const [whole, fraction = ''] = normalized.split('.');
  const minor = `${whole}${fraction.padEnd(2, '0')}`;
  const result = Number(minor);
  return Number.isSafeInteger(result) ? result : null;
}

export function validateAllocations(
  payment: Pick<CommercialPayment, 'amount' | 'currency'>,
  statements: Statement[],
  values: Record<string, string>,
): AllocationValidation {
  const errors: Record<string, string> = {};
  const allocations: Array<{ statement_id: string; amount_minor: number }> = [];
  let totalMinor = 0;

  Object.entries(values).forEach(([statementId, value]) => {
    if (!value.trim()) return;
    const amountMinor = decimalToMinor(value);
    const statement = statements.find((candidate) => candidate.id === statementId);
    if (amountMinor === null) {
      errors[statementId] =
        value.includes('.') && value.split('.')[1]?.length > 2
          ? 'Enter no more than 2 decimal places.'
          : 'Enter a valid non-negative amount.';
    } else if (amountMinor <= 0) {
      errors[statementId] = 'Enter an amount greater than zero.';
    } else if (!statement) {
      errors[statementId] = 'This bill is no longer available for allocation.';
    } else if (statement.currency !== payment.currency) {
      errors[statementId] = 'This bill currency does not match the payment currency.';
    } else if (amountMinor > statement.outstanding.minor) {
      errors[statementId] = "Amount cannot exceed this bill's remaining balance.";
    } else {
      allocations.push({ statement_id: statementId, amount_minor: amountMinor });
      totalMinor += amountMinor;
    }
  });

  const hasPositiveAllocation = allocations.length > 0;
  const hasExactTotal = totalMinor === payment.amount.minor;
  return { allocations, errors, totalMinor, isValid: hasPositiveAllocation && hasExactTotal && Object.keys(errors).length === 0 };
}

export function validateMonthlyAllocations(
  payment: Pick<SubscriptionPayment, 'amount_minor' | 'currency' | 'business'>,
  candidates: MonthlyCandidate[],
  values: Record<string, string>,
): MonthlyAllocationValidation {
  const errors: Record<string, string> = {};
  const allocations: Array<{ invoice_id: string; amount_minor: number }> = [];
  let totalMinor = 0;
  const seen = new Set<string>();

  Object.entries(values).forEach(([invoiceId, value]) => {
    if (!value.trim()) return;
    const amount = decimalToMinor(value);
    const invoice = candidates.find((row) => row.id === invoiceId);
    if (seen.has(invoiceId)) errors[invoiceId] = 'Duplicate invoice allocation.';
    else if (amount === null || amount <= 0) errors[invoiceId] = 'Enter a valid amount greater than zero with at most 2 decimals.';
    else if (!invoice || invoice.business_id !== payment.business?.id) errors[invoiceId] = 'Invoice is not available for this restaurant.';
    else if (invoice.invoice_status !== 'finalized' || invoice.outstanding_minor <= 0) errors[invoiceId] = 'Only outstanding finalized invoices can be allocated.';
    else if (invoice.currency !== payment.currency) errors[invoiceId] = 'Invoice currency does not match the payment currency.';
    else if (amount > invoice.outstanding_minor) errors[invoiceId] = 'Amount exceeds this invoice outstanding balance.';
    else {
      seen.add(invoiceId);
      allocations.push({ invoice_id: invoiceId, amount_minor: amount });
      totalMinor += amount;
    }
  });

  return { allocations, errors, totalMinor, isValid: allocations.length > 0 && totalMinor === payment.amount_minor && Object.keys(errors).length === 0 };
}

export async function loadOutstandingStatements(businessId: string): Promise<Statement[]> {
  const filters = { status: 'finalized', outstanding_only: true, per_page: 100 };
  const firstPage = await commercialBillingAdminApi.statements(businessId, filters);
  if (firstPage.meta.last_page <= 1) return firstPage.data;
  const remainingPages = await Promise.all(
    Array.from({ length: firstPage.meta.last_page - 1 }, (_, index) =>
      commercialBillingAdminApi.statements(businessId, { ...filters, page: index + 2 }),
    ),
  );
  return [...firstPage.data, ...remainingPages.flatMap((page) => page.data)];
}

interface UnifiedPaymentRow {
  id: string;
  billing_model: 'pay_per_order' | 'monthly_subscription';
  business?: { id: string; name: string; slug?: string };
  amount_formatted: string;
  amount_minor: number;
  currency: string;
  payment_method: string;
  external_reference: string | null;
  submitted_at: string | null;
  status: CommercialPaymentStatus;
  has_proof: boolean;
}

function FinancePaymentsContent({
  businessIdParam,
  clearBusinessFilter,
}: {
  businessIdParam?: string;
  clearBusinessFilter?: () => void;
} = {}) {
  const queryClient = useQueryClient();
  const inRouter = useInRouterContext();
  const [searchParams, setSearchParams] = inRouter ? useSearchParams() : [new URLSearchParams(), () => {}];

  const model = (searchParams.get('model') as 'all' | 'ppo' | 'monthly') || 'all';
  const currencyParam = searchParams.get('currency') || undefined;

  const [search, setSearch] = useState('');
  const [status, setStatus] = useState<CommercialPaymentStatus | ''>('pending_verification');
  const [method, setMethod] = useState<CommercialPaymentMethod | ''>('');
  const [from, setFrom] = useState('');
  const [to, setTo] = useState('');
  const [page, setPage] = useState(1);

  // Selected payment state: { id, model }
  const [selectedItem, setSelectedItem] = useState<{ id: string; model: 'pay_per_order' | 'monthly_subscription' } | null>(null);

  // PPO Review state
  const [ppoVerifyOpen, setPpoVerifyOpen] = useState(false);
  const [ppoReasonMode, setPpoReasonMode] = useState<'reject' | 'reverse' | null>(null);
  const [ppoReason, setPpoReason] = useState('');
  const [ppoAllocations, setPpoAllocations] = useState<Record<string, string>>({});
  const [ppoProof, setPpoProof] = useState<{ paymentId: string; url: string } | null>(null);
  const [ppoProofError, setPpoProofError] = useState<string | null>(null);
  const [ppoProofLoading, setPpoProofLoading] = useState(false);
  const ppoProofUrlRef = useRef<string | null>(null);
  const ppoProofRequestRef = useRef(0);
  const selectedPpoPaymentRef = useRef<string | null>(null);

  // Monthly Review state
  const [monthlyInvoicePage, setMonthlyInvoicePage] = useState(1);
  const [monthlyValues, setMonthlyValues] = useState<Record<string, string>>({});
  const [monthlyCandidates, setMonthlyCandidates] = useState<Record<string, MonthlyCandidate>>({});
  const [monthlyConfirmedState, setMonthlyConfirmedState] = useState<string | null>(null);
  const [monthlyReasonMode, setMonthlyReasonMode] = useState<'reject' | 'reverse' | null>(null);
  const [monthlyReason, setMonthlyReason] = useState('');
  const [monthlyProof, setMonthlyProof] = useState<{ id: string; url: string } | null>(null);
  const [monthlyProofLoading, setMonthlyProofLoading] = useState(false);
  const [monthlyProofError, setMonthlyProofError] = useState<string | null>(null);
  const monthlyProofRef = useRef<string | null>(null);
  const monthlyProofRequestRef = useRef(0);
  const monthlyPageCandidateIds = useRef<Record<number, string[]>>({});

  const updateModel = (newModel: 'all' | 'ppo' | 'monthly') => {
    if (!inRouter) return;
    const next = new URLSearchParams(searchParams);
    if (newModel === 'all') {
      next.delete('model');
    } else {
      next.set('model', newModel);
    }
    setSearchParams(next, { replace: true });
    setPage(1);
  };

  const clearPpoProof = useCallback(() => {
    ppoProofRequestRef.current += 1;
    if (ppoProofUrlRef.current) URL.revokeObjectURL(ppoProofUrlRef.current);
    ppoProofUrlRef.current = null;
    setPpoProof(null);
    setPpoProofError(null);
    setPpoProofLoading(false);
  }, []);

  const clearMonthlyProof = useCallback(() => {
    monthlyProofRequestRef.current += 1;
    if (monthlyProofRef.current) URL.revokeObjectURL(monthlyProofRef.current);
    monthlyProofRef.current = null;
    setMonthlyProof(null);
    setMonthlyProofError(null);
    setMonthlyProofLoading(false);
  }, []);

  const closePayment = useCallback(() => {
    selectedPpoPaymentRef.current = null;
    clearPpoProof();
    clearMonthlyProof();
    setSelectedItem(null);
    setPpoVerifyOpen(false);
    setPpoReasonMode(null);
    setPpoReason('');
    setMonthlyReasonMode(null);
    setMonthlyReason('');
  }, [clearPpoProof, clearMonthlyProof]);

  useEffect(() => () => {
    clearPpoProof();
    clearMonthlyProof();
  }, [clearPpoProof, clearMonthlyProof]);

  useEffect(() => {
    setPage(1);
  }, [search, status, method, from, to, businessIdParam]);

  // Unified Query (Authoritative DB-level pagination for All models)
  const unifiedFilters = {
    page,
    per_page: 20,
    model: 'all' as const,
    business_id: businessIdParam,
    currency: currencyParam,
    search: search || undefined,
    status: status || undefined,
    payment_method: method || undefined,
    date_from: from || undefined,
    date_to: to || undefined,
  };
  const unifiedList = useQuery({
    queryKey: ['unified-finance-payments', unifiedFilters],
    queryFn: () => unifiedFinanceAdminApi.payments(unifiedFilters).catch(() => null),
    enabled: model === 'all',
  });

  // PPO Query
  const ppoFilters = {
    page,
    per_page: 20,
    business_id: businessIdParam,
    search: search || undefined,
    status: status || undefined,
    payment_method: method || undefined,
    submitted_from: from || undefined,
    submitted_to: to || undefined,
  };
  const ppoList = useQuery({
    queryKey: ['finance-payments', ppoFilters],
    queryFn: () => commercialBillingAdminApi.payments(ppoFilters),
    enabled: model === 'all' || model === 'ppo',
  });

  // Monthly Query
  const monthlyFilters = {
    page,
    per_page: 20,
    business_id: businessIdParam,
    search: search || undefined,
    status: (status || undefined) as SubscriptionPaymentStatus | undefined,
    payment_method: (method || undefined) as SubscriptionPaymentMethod | undefined,
    submitted_from: from || undefined,
    submitted_to: to || undefined,
  };
  const monthlyList = useQuery({
    queryKey: ['admin-subscription-payments', monthlyFilters],
    queryFn: () =>
      subscriptionBillingAdminApi
        .payments(monthlyFilters)
        .catch(() => ({ data: [], meta: { current_page: 1, last_page: 1, per_page: 20, total: 0 } })),
    enabled: model === 'all' || model === 'monthly',
  });

  // Unified items list
  const unifiedRows: UnifiedPaymentRow[] = useMemo(() => {
    if (model === 'all' && unifiedList.data?.data && unifiedList.data.data.length > 0) {
      return (unifiedList.data.data).map((row) => ({
        id: row.id,
        billing_model: row.billing_model === 'monthly' ? 'monthly_subscription' : 'pay_per_order',
        business: { id: row.business_id, name: row.business_name },
        amount_formatted: formatMoneyMinor(row.amount_minor, row.currency),
        amount_minor: row.amount_minor,
        currency: row.currency,
        payment_method: row.payment_method as CommercialPaymentMethod,
        external_reference: row.reference,
        submitted_at: row.submitted_at,
        status: row.status as CommercialPaymentStatus,
        has_proof: row.has_proof,
      }));
    }

    if (model === 'ppo' || (model === 'all' && (!unifiedList.data?.data || unifiedList.data.data.length === 0))) {
      const ppoRows = (ppoList.data?.data ?? []).map((row) => ({
        id: row.id,
        billing_model: 'pay_per_order' as const,
        business: row.business,
        amount_formatted: money(row.amount),
        amount_minor: row.amount.minor,
        currency: row.currency,
        payment_method: row.payment_method,
        external_reference: row.external_reference,
        submitted_at: row.submitted_at,
        status: row.status,
        has_proof: row.has_proof,
      }));
      if (model === 'ppo') return ppoRows;
      const monthlyRows = (monthlyList.data?.data ?? []).map((row) => ({
        id: row.id,
        billing_model: 'monthly_subscription' as const,
        business: row.business,
        amount_formatted: formatMoneyMinor(row.amount_minor, row.currency),
        amount_minor: row.amount_minor,
        currency: row.currency,
        payment_method: row.payment_method,
        external_reference: row.external_reference,
        submitted_at: row.submitted_at,
        status: row.status as CommercialPaymentStatus,
        has_proof: row.has_proof,
      }));
      return [...ppoRows, ...monthlyRows].sort((a, b) => {
        const timeA = a.submitted_at ? new Date(a.submitted_at).getTime() : 0;
        const timeB = b.submitted_at ? new Date(b.submitted_at).getTime() : 0;
        return timeB - timeA;
      });
    }

    if (model === 'monthly') {
      return (monthlyList.data?.data ?? []).map((row) => ({
        id: row.id,
        billing_model: 'monthly_subscription',
        business: row.business,
        amount_formatted: formatMoneyMinor(row.amount_minor, row.currency),
        amount_minor: row.amount_minor,
        currency: row.currency,
        payment_method: row.payment_method,
        external_reference: row.external_reference,
        submitted_at: row.submitted_at,
        status: row.status as CommercialPaymentStatus,
        has_proof: row.has_proof,
      }));
    }

    return [];
  }, [model, unifiedList.data, ppoList.data, monthlyList.data]);

  // Selected PPO Payment Detail
  const ppoSelected = useQuery({
    queryKey: ['finance-payment', selectedItem?.id],
    queryFn: () => commercialBillingAdminApi.payment(selectedItem!.id),
    enabled: selectedItem?.model === 'pay_per_order',
  });
  const ppoPayment = ppoSelected.data;

  // Selected Monthly Payment Detail
  const monthlySelected = useQuery({
    queryKey: ['admin-subscription-payment', selectedItem?.id],
    queryFn: () => subscriptionBillingAdminApi.payment(selectedItem!.id),
    enabled: selectedItem?.model === 'monthly_subscription',
  });
  const monthlyPayment = monthlySelected.data;

  // Statements for PPO verification
  const ppoStatements = useQuery({
    queryKey: ['finance-payment-statements', ppoPayment?.business?.id],
    queryFn: () => loadOutstandingStatements(ppoPayment!.business!.id),
    enabled: ppoVerifyOpen && !!ppoPayment?.business?.id,
  });

  const ppoValidation = useMemo(
    () =>
      ppoPayment && ppoStatements.data
        ? validateAllocations(ppoPayment, ppoStatements.data, ppoAllocations)
        : { allocations: [], errors: {}, totalMinor: 0, isValid: false },
    [ppoPayment, ppoStatements.data, ppoAllocations],
  );
  const ppoRemaining = ppoPayment ? ppoPayment.amount.minor - ppoValidation.totalMinor : 0;

  // Invoices for Monthly verification
  const monthlyInvoices = useQuery({
    queryKey: ['admin-subscription-payment-invoices', monthlyPayment?.business?.id, monthlyInvoicePage],
    queryFn: () =>
      subscriptionBillingAdminApi.invoices(monthlyPayment!.business!.id, {
        outstanding_only: true,
        page: monthlyInvoicePage,
        per_page: 10,
      }),
    enabled: monthlyPayment?.status === 'pending_verification' && !!monthlyPayment.business?.id,
  });

  useEffect(() => {
    if (!monthlyInvoices.data || !monthlyPayment?.business?.id) return;
    const previousIds = monthlyPageCandidateIds.current[monthlyInvoicePage] || [];
    const nextIds = monthlyInvoices.data.data.map((row) => row.id);
    monthlyPageCandidateIds.current[monthlyInvoicePage] = nextIds;
    setMonthlyCandidates((current) => {
      const next = { ...current };
      previousIds.filter((id) => !nextIds.includes(id)).forEach((id) => delete next[id]);
      monthlyInvoices.data.data.forEach((row) => {
        next[row.id] = { ...row, business_id: monthlyPayment.business!.id };
      });
      return next;
    });
  }, [monthlyInvoices.data, monthlyInvoicePage, monthlyPayment?.business?.id]);

  const monthlyValidation = useMemo(
    () =>
      monthlyPayment
        ? validateMonthlyAllocations(monthlyPayment, Object.values(monthlyCandidates), monthlyValues)
        : { allocations: [], errors: {}, totalMinor: 0, isValid: false },
    [monthlyPayment, monthlyCandidates, monthlyValues],
  );
  const monthlyRemaining = monthlyPayment ? monthlyPayment.amount_minor - monthlyValidation.totalMinor : 0;

  const monthlyAllocationState = useMemo(() => {
    if (!monthlyPayment) return '';
    return JSON.stringify({
      payment: [monthlyPayment.id, monthlyPayment.business?.id, monthlyPayment.amount_minor, monthlyPayment.currency],
      allocations: Object.entries(monthlyValues)
        .filter(([, value]) => value.trim())
        .sort(([left], [right]) => left.localeCompare(right))
        .map(([invoiceId, value]) => {
          const invoice = monthlyCandidates[invoiceId];
          return [
            invoiceId,
            value.trim(),
            invoice?.invoice_number,
            invoice?.invoice_status,
            invoice?.currency,
            invoice?.outstanding_minor,
          ];
        }),
    });
  }, [monthlyPayment, monthlyValues, monthlyCandidates]);
  const monthlyConfirmFunds =
    monthlyConfirmedState !== null && monthlyConfirmedState === monthlyAllocationState;

  // Invalidate all queries on decision
  const invalidateAll = () => {
    queryClient.invalidateQueries({ queryKey: ['unified-finance-payments'] });
    queryClient.invalidateQueries({ queryKey: ['unified-finance-overview'] });
    queryClient.invalidateQueries({ queryKey: ['finance-payments'] });
    queryClient.invalidateQueries({ queryKey: ['admin-subscription-payments'] });
    queryClient.invalidateQueries({ queryKey: ['finance-overview'] });
    queryClient.invalidateQueries({ queryKey: ['admin-subscription-overview'] });
    if (selectedItem?.id) {
      queryClient.invalidateQueries({ queryKey: ['finance-payment', selectedItem.id] });
      queryClient.invalidateQueries({ queryKey: ['admin-subscription-payment', selectedItem.id] });
    }
    queryClient.invalidateQueries({ queryKey: ['finance-payment-statements'] });
    queryClient.invalidateQueries({ queryKey: ['admin-subscription-payment-invoices'] });
  };

  // PPO Mutations
  const ppoVerify = useMutation({
    mutationFn: () => commercialBillingAdminApi.verifyPayment(ppoPayment!.id, ppoValidation.allocations),
    onSuccess: () => {
      toast.success('PPO Payment verified');
      setPpoVerifyOpen(false);
      invalidateAll();
    },
    onError: (error: Error) => toast.error(error.message),
  });

  const ppoRejectReverse = useMutation({
    mutationFn: () =>
      ppoReasonMode === 'reject'
        ? commercialBillingAdminApi.rejectPayment(ppoPayment!.id, ppoReason.trim())
        : commercialBillingAdminApi.reversePayment(ppoPayment!.id, ppoReason.trim()),
    onSuccess: () => {
      toast.success(ppoReasonMode === 'reject' ? 'PPO Payment rejected' : 'PPO Verification reversed');
      setPpoReasonMode(null);
      setPpoReason('');
      invalidateAll();
    },
    onError: (error: Error) => toast.error(error.message),
  });

  // Monthly Mutations
  const monthlyVerify = useMutation({
    mutationFn: () => subscriptionBillingAdminApi.verifyPayment(monthlyPayment!.id, monthlyValidation.allocations),
    onSuccess: () => {
      toast.success('Monthly Payment verified');
      setMonthlyConfirmedState(null);
      invalidateAll();
    },
    onError: (error: Error) => toast.error(error.message),
  });

  const monthlyRejectReverse = useMutation({
    mutationFn: () =>
      monthlyReasonMode === 'reject'
        ? subscriptionBillingAdminApi.rejectPayment(monthlyPayment!.id, monthlyReason.trim())
        : subscriptionBillingAdminApi.reversePayment(monthlyPayment!.id, monthlyReason.trim()),
    onSuccess: () => {
      toast.success(monthlyReasonMode === 'reject' ? 'Monthly Payment rejected' : 'Monthly Verification reversed');
      setMonthlyReasonMode(null);
      setMonthlyReason('');
      invalidateAll();
    },
    onError: (error: Error) => toast.error(error.message),
  });

  const viewPpoProof = async () => {
    if (!ppoPayment || ppoProofLoading) return;
    const paymentId = ppoPayment.id;
    const requestId = ++ppoProofRequestRef.current;
    if (ppoProofUrlRef.current) URL.revokeObjectURL(ppoProofUrlRef.current);
    ppoProofUrlRef.current = null;
    setPpoProof(null);
    setPpoProofError(null);
    setPpoProofLoading(true);
    try {
      const url = URL.createObjectURL(await commercialBillingAdminApi.paymentProof(paymentId));
      if (requestId !== ppoProofRequestRef.current || selectedPpoPaymentRef.current !== paymentId) {
        URL.revokeObjectURL(url);
        return;
      }
      ppoProofUrlRef.current = url;
      setPpoProof({ paymentId, url });
    } catch (error) {
      if (requestId === ppoProofRequestRef.current && selectedPpoPaymentRef.current === paymentId) {
        setPpoProofError(error instanceof Error ? error.message : 'Proof could not be loaded.');
      }
    } finally {
      if (requestId === ppoProofRequestRef.current) setPpoProofLoading(false);
    }
  };

  const viewMonthlyProof = async () => {
    if (!monthlyPayment || monthlyProofLoading || !monthlyPayment.has_proof) return;
    const id = monthlyPayment.id;
    const requestId = ++monthlyProofRequestRef.current;
    setMonthlyProofLoading(true);
    setMonthlyProofError(null);
    try {
      const url = URL.createObjectURL(await subscriptionBillingAdminApi.paymentProof(id));
      if (requestId !== monthlyProofRequestRef.current || id !== selectedItem?.id) {
        URL.revokeObjectURL(url);
        return;
      }
      if (monthlyProofRef.current) URL.revokeObjectURL(monthlyProofRef.current);
      monthlyProofRef.current = url;
      setMonthlyProof({ id, url });
    } catch (error) {
      if (requestId === monthlyProofRequestRef.current)
        setMonthlyProofError(error instanceof Error ? error.message : 'Proof unavailable.');
    } finally {
      if (requestId === monthlyProofRequestRef.current) setMonthlyProofLoading(false);
    }
  };

  const openReviewFor = (id: string, modelType: 'pay_per_order' | 'monthly_subscription') => {
    selectedPpoPaymentRef.current = id;
    clearPpoProof();
    clearMonthlyProof();
    setMonthlyInvoicePage(1);
    setMonthlyValues({});
    setMonthlyCandidates({});
    monthlyPageCandidateIds.current = {};
    setMonthlyConfirmedState(null);
    setSelectedItem({ id, model: modelType });
  };

  const isListLoading =
    model === 'all'
      ? unifiedList.isLoading
      : model === 'monthly'
      ? monthlyList.isLoading
      : ppoList.isLoading;
  const isListError =
    model === 'all'
      ? unifiedList.isError
      : model === 'monthly'
      ? monthlyList.isError
      : ppoList.isError;

  const metaLastPage =
    model === 'all'
      ? unifiedList.data?.meta?.last_page || 1
      : model === 'monthly'
      ? monthlyList.data?.meta?.last_page || 1
      : ppoList.data?.meta?.last_page || 1;
  const metaCurrentPage =
    model === 'all'
      ? unifiedList.data?.meta?.current_page || 1
      : model === 'monthly'
      ? monthlyList.data?.meta?.current_page || 1
      : ppoList.data?.meta?.current_page || 1;

  return (
    <div className="space-y-5">
      <header>
        <p className="text-xs font-bold uppercase tracking-[.18em] text-emerald-600">Platform Finance</p>
        <h1 className="mt-1 text-2xl font-bold text-slate-900">Payments</h1>
        <p className="mt-1 text-sm text-slate-500">
          Restaurant payments submitted to OrderPilot for manual SuperAdmin verification.
        </p>
        <p className="mt-3 flex gap-2 rounded-xl border border-amber-200 bg-amber-50 p-3 text-xs text-amber-900">
          <ShieldCheck className="h-4 w-4 shrink-0" />
          Submitted proof is evidence only. Verify only after confirming the money in OrderPilot&apos;s receiving account.
        </p>
      </header>

      {/* Model Filter Bar */}
      <div className="flex flex-wrap items-center justify-between gap-3 rounded-2xl border bg-white p-3 shadow-xs">
        <div className="flex items-center gap-2">
          <Layers className="h-4 w-4 text-indigo-600" />
          <span className="text-xs font-semibold uppercase tracking-wider text-slate-500">Billing Model:</span>
          <div className="inline-flex rounded-lg border border-slate-200 bg-slate-50 p-0.5">
            <button
              type="button"
              aria-label="Filter All Models"
              onClick={() => updateModel('all')}
              className={`rounded-md px-3 py-1 text-xs font-semibold transition ${
                model === 'all' ? 'bg-white text-slate-900 shadow-xs' : 'text-slate-600 hover:text-slate-900'
              }`}
            >
              All Models
            </button>
            <button
              type="button"
              aria-label="Filter PPO"
              onClick={() => updateModel('ppo')}
              className={`rounded-md px-3 py-1 text-xs font-semibold transition ${
                model === 'ppo' ? 'bg-white text-slate-900 shadow-xs' : 'text-slate-600 hover:text-slate-900'
              }`}
            >
              Pay-Per-Order (PPO)
            </button>
            <button
              type="button"
              aria-label="Filter Monthly"
              onClick={() => updateModel('monthly')}
              className={`rounded-md px-3 py-1 text-xs font-semibold transition ${
                model === 'monthly' ? 'bg-white text-slate-900 shadow-xs' : 'text-slate-600 hover:text-slate-900'
              }`}
            >
              Monthly Subscriptions
            </button>
          </div>
        </div>

        {businessIdParam && (
          <div className="flex items-center gap-2 rounded-xl border border-blue-200 bg-blue-50 px-3 py-1 text-xs text-blue-900">
            <span className="font-semibold">Restaurant ID:</span>
            <code className="rounded bg-blue-100 px-1 py-0.5 font-mono">{businessIdParam}</code>
            {clearBusinessFilter && (
              <Button
                type="button"
                size="sm"
                variant="ghost"
                onClick={clearBusinessFilter}
                className="h-5 px-1.5 text-xs text-blue-700 hover:bg-blue-100"
              >
                Clear
              </Button>
            )}
          </div>
        )}
      </div>

      {/* Query Filters */}
      <div className="flex flex-wrap gap-2 rounded-2xl border bg-white p-3">
        <div className="relative min-w-52 flex-1">
          <Search className="absolute left-3 top-3 h-4 w-4 text-slate-400" />
          <Input
            aria-label="Search payments"
            value={search}
            onChange={(event) => setSearch(event.target.value)}
            className="pl-9"
            placeholder="Restaurant, reference or payment ID"
          />
        </div>
        <select
          aria-label="Filter payment status"
          value={status}
          onChange={(event) => setStatus(event.target.value as CommercialPaymentStatus | '')}
          className="rounded-xl border px-3 text-sm"
        >
          <option value="">All statuses</option>
          {statuses.map(([id, label]) => (
            <option key={id} value={id}>
              {label}
            </option>
          ))}
        </select>
        <select
          aria-label="Filter payment method"
          value={method}
          onChange={(event) => setMethod(event.target.value as CommercialPaymentMethod | '')}
          className="rounded-xl border px-3 text-sm"
        >
          <option value="">All methods</option>
          {['bank_transfer', 'easypaisa', 'jazzcash', 'raast', 'cash', 'other'].map((value) => (
            <option key={value} value={value}>
              {value.replace('_', ' ')}
            </option>
          ))}
        </select>
        <Input
          aria-label="Submitted from"
          type="date"
          value={from}
          onChange={(event) => setFrom(event.target.value)}
          className="w-auto"
        />
        <Input
          aria-label="Submitted to"
          type="date"
          value={to}
          onChange={(event) => setTo(event.target.value)}
          className="w-auto"
        />
      </div>

      {/* Unified Table */}
      <section className="overflow-x-auto rounded-2xl border bg-white">
        <table className="min-w-[950px] w-full text-sm">
          <thead className="bg-slate-50 text-left text-xs text-slate-500">
            <tr>
              {['Restaurant', 'Model', 'Amount', 'Method', 'Reference', 'Submitted', 'Proof', 'Status', 'Action'].map(
                (header) => (
                  <th className="p-4 font-semibold" key={header}>
                    {header}
                  </th>
                ),
              )}
            </tr>
          </thead>
          <tbody>
            {isListLoading ? (
              <tr>
                <td colSpan={9} className="p-8 text-center">
                  <Loader2 className="mx-auto animate-spin" />
                </td>
              </tr>
            ) : isListError ? (
              <tr>
                <td colSpan={9} className="p-8 text-center text-rose-600">
                  Payments could not be loaded.
                </td>
              </tr>
            ) : unifiedRows.length ? (
              unifiedRows.map((row) => (
                <tr key={`${row.billing_model}-${row.id}`} className="border-t hover:bg-slate-50">
                  <td className="p-4 font-medium">
                    {row.business?.name || 'Restaurant'}
                    {row.business?.slug && (
                      <div className="font-mono text-[10px] text-slate-400">{row.business.slug}</div>
                    )}
                  </td>
                  <td className="p-4">
                    {row.billing_model === 'monthly_subscription' ? (
                      <Badge variant="outline" className="border-indigo-200 bg-indigo-50 text-indigo-700">
                        Monthly
                      </Badge>
                    ) : (
                      <Badge variant="outline" className="border-slate-300 bg-slate-50 text-slate-700">
                        PPO
                      </Badge>
                    )}
                  </td>
                  <td className="p-4 font-semibold">{row.amount_formatted}</td>
                  <td className="p-4 capitalize">{row.payment_method.replace('_', ' ')}</td>
                  <td className="p-4">{row.external_reference || '—'}</td>
                  <td className="p-4 text-xs">{date(row.submitted_at)}</td>
                  <td className="p-4">
                    {row.has_proof ? (
                      <Badge variant="outline" className="border-emerald-200 bg-emerald-50 text-emerald-700">
                        Proof attached
                      </Badge>
                    ) : (
                      <Badge variant="outline" className="border-amber-200 bg-amber-50 text-amber-700">
                        No proof
                      </Badge>
                    )}
                  </td>
                  <td className="p-4">
                    <Status value={row.status} />
                  </td>
                  <td className="p-4">
                    <Button size="sm" variant="outline" onClick={() => openReviewFor(row.id, row.billing_model)}>
                      Review
                    </Button>
                  </td>
                </tr>
              ))
            ) : (
              <tr>
                <td colSpan={9} className="p-8 text-center text-slate-500">
                  {status === 'pending_verification' ? 'No payments need checking.' : 'No restaurant payment claims yet.'}
                </td>
              </tr>
            )}
          </tbody>
        </table>
      </section>

      {/* Pagination */}
      <div className="flex justify-end gap-2 text-sm">
        <Button variant="outline" size="sm" disabled={page <= 1} onClick={() => setPage(page - 1)}>
          Previous
        </Button>
        <span className="py-2">
          Page {metaCurrentPage} of {metaLastPage}
        </span>
        <Button variant="outline" size="sm" disabled={page >= metaLastPage} onClick={() => setPage(page + 1)}>
          Next
        </Button>
      </div>

      {/* PPO Review Sheet */}
      {selectedItem?.model === 'pay_per_order' && (
        <Sheet open={Boolean(selectedItem)} onOpenChange={(open) => !open && closePayment()}>
          <SheetContent className="overflow-y-auto sm:max-w-xl">
            <SheetHeader>
              <div className="flex items-center gap-2">
                <Badge variant="outline" className="border-slate-300 bg-slate-50 text-slate-700">PPO</Badge>
                <SheetTitle>PPO Payment review</SheetTitle>
              </div>
              <SheetDescription>{ppoPayment?.business?.name || 'Loading payment details'}</SheetDescription>
            </SheetHeader>
            {ppoSelected.isLoading ? (
              <Loader2 className="mt-8 animate-spin" />
            ) : (
              ppoPayment && (
                <div className="space-y-5 pt-5">
                  <div className="grid grid-cols-2 gap-3 text-sm">
                    <Info label="Amount" value={money(ppoPayment.amount)} />
                    <Info label="Status" value={statusLabel(ppoPayment.status)} />
                    <Info label="Method" value={ppoPayment.payment_method.replace('_', ' ')} />
                    <Info label="Reference" value={ppoPayment.external_reference || '—'} />
                    <Info label="Submitted" value={date(ppoPayment.submitted_at)} />
                    <Info label="Notes" value={ppoPayment.notes || 'None'} />
                  </div>
                  <PaymentHistory payment={ppoPayment} />
                  <section>
                    <h3 className="font-semibold">Proof</h3>
                    {ppoPayment.has_proof ? (
                      <div className="mt-2 rounded-xl border p-3 text-sm">
                        <p>
                          {ppoPayment.proof?.original_name || 'Payment proof'} ·{' '}
                          {ppoPayment.proof?.file_size_bytes?.toLocaleString()} bytes
                        </p>
                        <Button className="mt-2" size="sm" variant="outline" onClick={viewPpoProof} disabled={ppoProofLoading}>
                          <Eye className="mr-1 h-4 w-4" />
                          {ppoProofLoading ? 'Loading proof…' : 'View Proof'}
                        </Button>
                        {ppoProofError && <p className="mt-2 text-xs text-rose-600">{ppoProofError}</p>}
                        {ppoProof?.paymentId === ppoPayment.id && (
                          <div className="mt-3 h-72 overflow-hidden rounded border">
                            {ppoPayment.proof?.mime_type === 'application/pdf' ? (
                              <iframe title="Payment proof preview" src={ppoProof.url} className="h-full w-full" />
                            ) : (
                              <img src={ppoProof.url} alt="Payment proof" className="h-full w-full object-contain" />
                            )}
                          </div>
                        )}
                        <p className="mt-2 text-xs text-amber-700">Evidence only — confirm against the receiving account.</p>
                      </div>
                    ) : (
                      <div className="mt-2 rounded-lg border border-amber-200 bg-amber-50 p-2.5 text-xs text-amber-800">
                        No proof attached. Manual payment verification requires immutable receipt evidence.
                      </div>
                    )}
                  </section>
                  <section>
                    <h3 className="font-semibold">Applied to bills</h3>
                    {ppoPayment.allocations.length ? (
                      <div className="mt-2 space-y-2">
                        {ppoPayment.allocations.map((allocation) => (
                          <div key={allocation.id} className="rounded-lg border p-2 text-sm">
                            {allocation.statement_number || 'Weekly bill'} — {money(allocation.amount)}{' '}
                            <span className="text-xs text-slate-500">{date(allocation.created_at)}</span>
                          </div>
                        ))}
                      </div>
                    ) : (
                      <p className="text-sm text-slate-500">No bills applied yet.</p>
                    )}
                    {ppoPayment.status === 'reversed' && (
                      <p className="mt-2 text-xs text-amber-700">
                        This verification was reversed. The original bill allocation remains visible for audit history but
                        no longer counts as payment.
                      </p>
                    )}
                  </section>
                  {ppoPayment.status === 'pending_verification' && (
                    <div className="flex gap-2">
                      <Button
                        onClick={() => {
                          setPpoAllocations({});
                          setPpoVerifyOpen(true);
                        }}
                      >
                        Verify Payment
                      </Button>
                      <Button
                        variant="destructive"
                        onClick={() => {
                          setPpoReason('');
                          setPpoReasonMode('reject');
                        }}
                      >
                        Reject
                      </Button>
                    </div>
                  )}
                  {ppoPayment.status === 'verified' && (
                    <Button
                      variant="destructive"
                      onClick={() => {
                        setPpoReason('');
                        setPpoReasonMode('reverse');
                      }}
                    >
                      Reverse Verification
                    </Button>
                  )}
                </div>
              )
            )}
          </SheetContent>
        </Sheet>
      )}

      {/* Monthly Review Sheet */}
      {selectedItem?.model === 'monthly_subscription' && (
        <Sheet open={Boolean(selectedItem)} onOpenChange={(open) => !open && closePayment()}>
          <SheetContent className="w-full overflow-y-auto sm:max-w-xl">
            <SheetHeader>
              <div className="flex items-center gap-2">
                <Badge variant="outline" className="border-indigo-200 bg-indigo-50 text-indigo-700">Monthly</Badge>
                <SheetTitle>Monthly payment review</SheetTitle>
              </div>
              <SheetDescription>{monthlyPayment?.business?.name || 'Loading payment'}</SheetDescription>
            </SheetHeader>
            {monthlySelected.isLoading ? (
              <Loader2 className="mt-8 animate-spin" />
            ) : monthlySelected.isError ? (
              <p className="mt-8 text-sm text-rose-600">Payment details could not be loaded.</p>
            ) : (
              monthlyPayment && (
                <div className="space-y-5 pt-5">
                  <div className="grid grid-cols-2 gap-3 text-sm">
                    <Info label="Restaurant" value={monthlyPayment.business?.name || '—'} />
                    <Info label="Amount" value={formatMoneyMinor(monthlyPayment.amount_minor, monthlyPayment.currency)} />
                    <Info label="Method" value={monthlyPayment.payment_method.replace('_', ' ')} />
                    <Info label="Reference" value={monthlyPayment.external_reference || '—'} />
                    <Info label="Submitted" value={date(monthlyPayment.submitted_at)} />
                    <Info label="Status" value={monthlyPayment.status.replace(/_/g, ' ')} />
                  </div>
                  <section>
                    <h3 className="font-semibold">Receipt evidence</h3>
                    {monthlyPayment.has_proof ? (
                      <div className="mt-2 rounded-lg border p-3 text-sm">
                        <p>
                          {monthlyPayment.proof?.original_name || 'Uploaded proof'} ·{' '}
                          {monthlyPayment.proof?.file_size_bytes?.toLocaleString()} bytes
                        </p>
                        <Button className="mt-2" size="sm" variant="outline" disabled={monthlyProofLoading} onClick={viewMonthlyProof}>
                          <Eye className="mr-1 h-4 w-4" />
                          {monthlyProofLoading ? 'Loading…' : 'View secure proof'}
                        </Button>
                        {monthlyProofError && <p className="mt-2 text-rose-600">{monthlyProofError}</p>}
                        {monthlyProof?.id === monthlyPayment.id &&
                          (monthlyPayment.proof?.mime_type === 'application/pdf' ? (
                            <iframe title="Monthly payment proof" src={monthlyProof.url} className="mt-3 h-72 w-full rounded border" />
                          ) : (
                            <img alt="Monthly payment proof" src={monthlyProof.url} className="mt-3 h-72 w-full rounded border object-contain" />
                          ))}
                      </div>
                    ) : (
                      <div className="mt-2 rounded-lg border border-amber-200 bg-amber-50 p-2.5 text-xs text-amber-800">
                        No proof attached. Manual payment verification requires immutable receipt evidence.
                      </div>
                    )}
                    <p className="mt-2 rounded-lg border border-amber-200 bg-amber-50 p-3 text-xs text-amber-900">
                      <ShieldCheck className="mr-1 inline h-4 w-4" />
                      Confirm the funds in OrderPilot&apos;s actual receiving account before verifying. Uploaded receipts may be reused or manipulated.
                    </p>
                  </section>
                  <section>
                    <h3 className="font-semibold">Existing allocations</h3>
                    {monthlyPayment.allocations.length ? (
                      monthlyPayment.allocations.map((row) => (
                        <p key={row.invoice_id} className="mt-1 text-sm">
                          {row.invoice_id}: {formatMoneyMinor(row.amount_minor, monthlyPayment.currency)}
                        </p>
                      ))
                    ) : (
                      <p className="text-sm text-slate-500">No verified allocations.</p>
                    )}
                  </section>
                  {monthlyPayment.status === 'pending_verification' && (
                    <MonthlyAllocationSection
                      payment={monthlyPayment}
                      page={monthlyInvoicePage}
                      setPage={setMonthlyInvoicePage}
                      invoices={monthlyInvoices.data?.data || []}
                      meta={monthlyInvoices.data?.meta}
                      loading={monthlyInvoices.isLoading}
                      error={monthlyInvoices.isError}
                      values={monthlyValues}
                      setValues={setMonthlyValues}
                      candidates={monthlyCandidates}
                      validation={monthlyValidation}
                      remaining={monthlyRemaining}
                      confirm={monthlyConfirmFunds}
                      setConfirm={(checked) => setMonthlyConfirmedState(checked ? monthlyAllocationState : null)}
                      submit={() => monthlyVerify.mutate()}
                      pending={monthlyVerify.isPending || monthlyRejectReverse.isPending}
                    />
                  )}
                  <div className="flex gap-2">
                    {monthlyPayment.status === 'pending_verification' && (
                      <Button
                        variant="destructive"
                        disabled={monthlyVerify.isPending || monthlyRejectReverse.isPending}
                        onClick={() => {
                          setMonthlyReason('');
                          setMonthlyReasonMode('reject');
                        }}
                      >
                        Reject claim
                      </Button>
                    )}
                    {monthlyPayment.status === 'verified' && (
                      <Button
                        variant="destructive"
                        disabled={monthlyVerify.isPending || monthlyRejectReverse.isPending}
                        onClick={() => {
                          setMonthlyReason('');
                          setMonthlyReasonMode('reverse');
                        }}
                      >
                        Reverse verification
                      </Button>
                    )}
                  </div>
                  {monthlyPayment.status === 'rejected' && (
                    <Info
                      label="Rejection"
                      value={`${date(monthlyPayment.rejected_at)} · ${monthlyPayment.rejection_reason || 'No reason recorded'}`}
                    />
                  )}
                  {monthlyPayment.status === 'reversed' && (
                    <Info
                      label="Reversal"
                      value={`${date(monthlyPayment.reversed_at)} · ${monthlyPayment.reversal_reason || 'No reason recorded'}`}
                    />
                  )}
                </div>
              )
            )}
          </SheetContent>
        </Sheet>
      )}

      {/* PPO Allocation Dialog */}
      <Dialog open={ppoVerifyOpen} onOpenChange={setPpoVerifyOpen}>
        <DialogContent className="max-h-[90vh] max-w-2xl overflow-y-auto">
          <DialogHeader>
            <DialogTitle>Apply PPO payment to bills</DialogTitle>
            <DialogDescription>Allocate the entire payment before verifying it.</DialogDescription>
          </DialogHeader>
          {ppoPayment && (
            <>
              <div className="rounded-xl bg-slate-50 p-3 text-sm">
                <div>Payment {money(ppoPayment.amount)}</div>
                <div>Applied {ppoValidation.totalMinor} minor units</div>
                <div className={ppoRemaining === 0 ? 'text-emerald-700' : 'text-amber-700'}>
                  Remaining {ppoRemaining} minor units
                </div>
                {!ppoValidation.isValid && (
                  <p className="mt-2 text-xs text-amber-700">Payment must be fully applied before verification.</p>
                )}
              </div>
              {ppoStatements.isLoading ? (
                <Loader2 className="animate-spin" />
              ) : ppoStatements.isError ? (
                <p className="text-sm text-rose-600">Outstanding bills could not be loaded. Verification is unavailable.</p>
              ) : ppoStatements.data?.length ? (
                ppoStatements.data.map((statement) => (
                  <Allocation
                    key={statement.id}
                    statement={statement}
                    value={ppoAllocations[statement.id] || ''}
                    error={ppoValidation.errors[statement.id]}
                    onChange={(value) => setPpoAllocations((current) => ({ ...current, [statement.id]: value }))}
                  />
                ))
              ) : (
                <p className="text-sm text-slate-500">No outstanding finalized bills are available for this restaurant.</p>
              )}
              <DialogFooter>
                <Button variant="outline" onClick={() => setPpoVerifyOpen(false)}>
                  Cancel
                </Button>
                <Button
                  disabled={
                    !ppoValidation.isValid ||
                    ppoStatements.isLoading ||
                    ppoStatements.isError ||
                    ppoVerify.isPending
                  }
                  onClick={() => ppoVerify.mutate()}
                >
                  Verify Payment
                </Button>
              </DialogFooter>
            </>
          )}
        </DialogContent>
      </Dialog>

      {/* PPO Reason Dialog (Reject / Reverse) */}
      <Dialog open={Boolean(ppoReasonMode)} onOpenChange={(open) => !open && setPpoReasonMode(null)}>
        <DialogContent>
          <DialogHeader>
            <DialogTitle>{ppoReasonMode === 'reject' ? 'Reject PPO payment' : 'Reverse PPO verification'}</DialogTitle>
            <DialogDescription>
              {ppoReasonMode === 'reject'
                ? 'Rejecting does not mark the bill paid. The restaurant will need to submit a new payment claim if necessary.'
                : 'Reversal removes this payment’s settlement effect but preserves audit history and original allocations.'}
            </DialogDescription>
          </DialogHeader>
          <label className="text-sm font-medium">
            Reason
            <Input value={ppoReason} onChange={(event) => setPpoReason(event.target.value)} aria-label="Reason" />
          </label>
          <DialogFooter>
            <Button variant="outline" onClick={() => setPpoReasonMode(null)}>
              Cancel
            </Button>
            <Button
              variant="destructive"
              disabled={!ppoReason.trim() || ppoRejectReverse.isPending}
              onClick={() => ppoRejectReverse.mutate()}
            >
              {ppoRejectReverse.isPending
                ? 'Processing…'
                : ppoReasonMode === 'reject'
                ? 'Reject payment'
                : 'Reverse verification'}
            </Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>

      {/* Monthly Reason Dialog (Reject / Reverse) */}
      <Dialog open={Boolean(monthlyReasonMode)} onOpenChange={(open) => !open && setMonthlyReasonMode(null)}>
        <DialogContent>
          <DialogHeader>
            <DialogTitle>
              {monthlyReasonMode === 'reject' ? 'Reject Monthly payment claim' : 'Reverse verified Monthly payment'}
            </DialogTitle>
            <DialogDescription>
              {monthlyReasonMode === 'reject'
                ? 'A rejected claim does not settle any invoice.'
                : 'Reversal restores invoice outstanding balances while retaining allocation and audit history.'}
            </DialogDescription>
          </DialogHeader>
          <label className="text-sm font-medium">
            Reason
            <Input
              aria-label="Monthly payment decision reason"
              maxLength={500}
              value={monthlyReason}
              onChange={(e) => setMonthlyReason(e.target.value)}
            />
          </label>
          <DialogFooter>
            <Button variant="outline" onClick={() => setMonthlyReasonMode(null)}>
              Cancel
            </Button>
            <Button
              variant="destructive"
              disabled={!monthlyReason.trim() || monthlyRejectReverse.isPending}
              onClick={() => monthlyRejectReverse.mutate()}
            >
              {monthlyRejectReverse.isPending
                ? 'Processing…'
                : monthlyReasonMode === 'reject'
                ? 'Confirm reject'
                : 'Confirm reverse'}
            </Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>
    </div>
  );
}

function MonthlyAllocationSection({
  payment,
  page,
  setPage,
  invoices,
  meta,
  loading,
  error,
  values,
  setValues,
  candidates,
  validation,
  remaining,
  confirm,
  setConfirm,
  submit,
  pending,
}: {
  payment: SubscriptionPayment;
  page: number;
  setPage: (page: number) => void;
  invoices: SubscriptionInvoice[];
  meta?: { last_page: number };
  loading: boolean;
  error: boolean;
  values: Record<string, string>;
  setValues: React.Dispatch<React.SetStateAction<Record<string, string>>>;
  candidates: Record<string, MonthlyCandidate>;
  validation: MonthlyAllocationValidation;
  remaining: number;
  confirm: boolean;
  setConfirm: (value: boolean) => void;
  submit: () => void;
  pending: boolean;
}) {
  const selected = Object.entries(values)
    .filter(([, value]) => value.trim())
    .map(([invoiceId, value]) => ({ invoice: candidates[invoiceId], value, amountMinor: decimalToMinor(value) }));

  return (
    <section className="space-y-3">
      <h3 className="font-semibold">Allocate to outstanding invoices</h3>
      <div className="grid grid-cols-3 gap-2 rounded-lg bg-slate-50 p-3 text-sm">
        <Info label="Payment" value={formatMoneyMinor(payment.amount_minor, payment.currency)} />
        <Info label="Allocated" value={formatMoneyMinor(validation.totalMinor, payment.currency)} />
        <Info label="Remaining" value={formatMoneyMinor(remaining, payment.currency)} />
      </div>
      {loading ? (
        <Loader2 className="animate-spin" />
      ) : error ? (
        <p className="text-sm text-rose-600">Outstanding invoices could not be refreshed. Verification is blocked.</p>
      ) : invoices.length ? (
        invoices.map((invoice) => (
          <label key={invoice.id} className="block rounded-lg border p-3 text-sm">
            <span className="flex items-center gap-3">
              <span className="flex-1">
                <b>{invoice.invoice_number}</b>
                <br />
                <span className="text-xs text-slate-500">
                  Outstanding {formatMoneyMinor(invoice.outstanding_minor, invoice.currency)}
                </span>
              </span>
              <Input
                aria-label={`Allocation for ${invoice.invoice_number}`}
                inputMode="decimal"
                className="w-32"
                value={values[invoice.id] || ''}
                onChange={(e) => setValues((current) => ({ ...current, [invoice.id]: e.target.value }))}
              />
            </span>
            {validation.errors[invoice.id] && (
              <span className="mt-1 block text-xs text-rose-600">{validation.errors[invoice.id]}</span>
            )}
          </label>
        ))
      ) : (
        <p className="text-sm text-slate-500">No outstanding finalized invoices are available.</p>
      )}
      {meta && meta.last_page > 1 && (
        <div className="flex justify-end gap-2">
          <Button size="sm" variant="outline" disabled={page <= 1} onClick={() => setPage(page - 1)}>
            Previous invoices
          </Button>
          <Button size="sm" variant="outline" disabled={page >= meta.last_page} onClick={() => setPage(page + 1)}>
            Next invoices
          </Button>
        </div>
      )}
      <div aria-label="Complete allocation review" className="rounded-lg border border-slate-200 p-3">
        <h4 className="text-sm font-semibold">Complete allocation review</h4>
        {selected.length ? (
          <div className="mt-2 space-y-2">
            {selected.map(({ invoice, value, amountMinor }) => (
              <div key={invoice?.id || value} className="grid gap-1 rounded bg-slate-50 p-2 text-xs sm:grid-cols-[1fr_1fr_auto]">
                <span>
                  <b>{invoice?.invoice_number || 'Unknown invoice'}</b>
                  <br />
                  <span className="font-mono text-slate-500">{invoice?.id || 'Unavailable'}</span>
                </span>
                <span>
                  {amountMinor !== null && amountMinor > 0
                    ? formatMoneyMinor(amountMinor, invoice?.currency || payment.currency)
                    : `Invalid amount: ${value}`}
                </span>
                <span>{invoice?.currency || payment.currency}</span>
              </div>
            ))}
          </div>
        ) : (
          <p className="mt-1 text-xs text-slate-500">No invoices selected.</p>
        )}
        <div className="mt-3 grid grid-cols-2 gap-2 border-t pt-3 text-sm">
          <Info label="Total allocated" value={formatMoneyMinor(validation.totalMinor, payment.currency)} />
          <Info label="Remaining payment" value={formatMoneyMinor(remaining, payment.currency)} />
        </div>
      </div>
      {!validation.isValid && (
        <p className="text-xs text-amber-700">Allocations must exactly match the payment and satisfy every invoice constraint.</p>
      )}
      <label className="flex gap-2 rounded-lg border border-amber-200 bg-amber-50 p-3 text-xs">
        <input type="checkbox" checked={confirm} onChange={(e) => setConfirm(e.target.checked)} />
        I independently confirmed the transfer in OrderPilot&apos;s receiving account and reviewed the exact invoice allocations.
      </label>
      {!payment.has_proof && (
        <div className="rounded-lg border border-amber-200 bg-amber-50 p-3 text-xs text-amber-800" role="alert">
          <strong>Receipt evidence required:</strong> This payment claim cannot be verified without uploaded proof. The restaurant must upload proof before it can be verified.
        </div>
      )}
      <Button disabled={!validation.isValid || !confirm || pending || loading || error || !payment.has_proof} onClick={submit}>
        {pending ? 'Verifying…' : 'Verify payment'}
      </Button>
    </section>
  );
}

function FinancePaymentsWithRouter() {
  const [searchParams, setSearchParams] = useSearchParams();
  const businessIdParam = searchParams.get('business_id') || undefined;
  const clearBusinessFilter = () => {
    const next = new URLSearchParams(searchParams);
    next.delete('business_id');
    setSearchParams(next);
  };
  return <FinancePaymentsContent businessIdParam={businessIdParam} clearBusinessFilter={clearBusinessFilter} />;
}

function FinancePaymentsStandalone() {
  return <FinancePaymentsContent />;
}

export function FinancePayments() {
  const inRouter = useInRouterContext();
  if (inRouter) {
    return <FinancePaymentsWithRouter />;
  }
  return <FinancePaymentsStandalone />;
}

function Status({ value }: { value: CommercialPaymentStatus }) {
  return (
    <Badge
      variant={
        value === 'verified' ? 'success' : value === 'pending_verification' ? 'warning' : value === 'reversed' ? 'secondary' : 'danger'
      }
    >
      {statusLabel(value)}
    </Badge>
  );
}

function Info({ label, value }: { label: string; value: string }) {
  return (
    <div>
      <p className="text-xs text-slate-500">{label}</p>
      <p className="font-medium capitalize">{value}</p>
    </div>
  );
}

function PaymentHistory({ payment }: { payment: CommercialPayment }) {
  if (payment.status === 'verified')
    return (
      <section className="text-sm">
        <h3 className="font-semibold">Verification history</h3>
        <p>Verified at {date(payment.verified_at)}</p>
      </section>
    );
  if (payment.status === 'rejected')
    return (
      <section className="text-sm">
        <h3 className="font-semibold">Rejection history</h3>
        <p>Rejected at {date(payment.rejected_at)}</p>
        <p className="text-slate-500">{payment.rejection_reason || 'No reason recorded.'}</p>
      </section>
    );
  if (payment.status === 'reversed')
    return (
      <section className="text-sm">
        <h3 className="font-semibold">Reversal history</h3>
        <p>Reversed at {date(payment.reversed_at)}</p>
        <p className="text-slate-500">{payment.reversal_reason || 'No reason recorded.'}</p>
      </section>
    );
  return null;
}

function Allocation({
  statement,
  value,
  error,
  onChange,
}: {
  statement: Statement;
  value: string;
  error?: string;
  onChange: (value: string) => void;
}) {
  return (
    <label className="block rounded-xl border p-3 text-sm">
      <span className="flex items-center gap-3">
        <span className="flex-1">
          <b>{statement.statement_number}</b>
          <br />
          <span className="text-xs text-slate-500">
            Due {money(statement.outstanding)} · {statement.due_at ? date(statement.due_at) : 'No due date'}
          </span>
        </span>
        <Input
          aria-label={`Amount for ${statement.statement_number}`}
          inputMode="decimal"
          value={value}
          onChange={(event) => onChange(event.target.value)}
          className="w-32"
        />
      </span>
      {error && <span className="mt-1 block text-xs text-rose-600">{error}</span>}
    </label>
  );
}
