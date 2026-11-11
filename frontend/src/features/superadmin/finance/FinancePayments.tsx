import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { useInRouterContext, useSearchParams } from 'react-router-dom';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { Eye, Loader2, Search, ShieldCheck } from 'lucide-react';
import { toast } from 'sonner';
import { Badge } from '../../../components/ui/badge';
import { Button } from '../../../components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '../../../components/ui/dialog';
import { Input } from '../../../components/ui/input';
import { Sheet, SheetContent, SheetDescription, SheetHeader, SheetTitle } from '../../../components/ui/sheet';
import { commercialBillingAdminApi, type CommercialPayment, type CommercialPaymentMethod, type CommercialPaymentStatus, type Statement } from '../api/commercialBillingAdminApi';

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

const money = (value: { formatted: string }) => value.formatted;
const date = (value: string | null) => value ? new Date(value).toLocaleString() : '—';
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
    const statement = statements.find(candidate => candidate.id === statementId);
    if (amountMinor === null) {
      errors[statementId] = value.includes('.') && value.split('.')[1]?.length > 2
        ? 'Enter no more than 2 decimal places.'
        : 'Enter a valid non-negative amount.';
    } else if (amountMinor <= 0) {
      errors[statementId] = 'Enter an amount greater than zero.';
    } else if (!statement) {
      errors[statementId] = 'This bill is no longer available for allocation.';
    } else if (statement.currency !== payment.currency) {
      errors[statementId] = 'This bill currency does not match the payment currency.';
    } else if (amountMinor > statement.outstanding.minor) {
      errors[statementId] = 'Amount cannot exceed this bill\'s remaining balance.';
    } else {
      allocations.push({ statement_id: statementId, amount_minor: amountMinor });
      totalMinor += amountMinor;
    }
  });

  const hasPositiveAllocation = allocations.length > 0;
  const hasExactTotal = totalMinor === payment.amount.minor;
  return { allocations, errors, totalMinor, isValid: hasPositiveAllocation && hasExactTotal && Object.keys(errors).length === 0 };
}

export async function loadOutstandingStatements(businessId: string): Promise<Statement[]> {
  const filters = { status: 'finalized', outstanding_only: true, per_page: 100 };
  const firstPage = await commercialBillingAdminApi.statements(businessId, filters);
  if (firstPage.meta.last_page <= 1) return firstPage.data;
  const remainingPages = await Promise.all(
    Array.from({ length: firstPage.meta.last_page - 1 }, (_, index) => commercialBillingAdminApi.statements(businessId, { ...filters, page: index + 2 })),
  );
  return [...firstPage.data, ...remainingPages.flatMap(page => page.data)];
}

function FinancePaymentsContent({
  businessIdParam,
  clearBusinessFilter,
}: {
  businessIdParam?: string;
  clearBusinessFilter?: () => void;
} = {}) {
  const queryClient = useQueryClient();
  const [search, setSearch] = useState('');
  const [status, setStatus] = useState<CommercialPaymentStatus | ''>('pending_verification');
  const [method, setMethod] = useState<CommercialPaymentMethod | ''>('');
  const [from, setFrom] = useState('');
  const [to, setTo] = useState('');
  const [page, setPage] = useState(1);
  const [selectedId, setSelectedId] = useState<string | null>(null);
  const [verifyOpen, setVerifyOpen] = useState(false);
  const [reasonMode, setReasonMode] = useState<'reject' | 'reverse' | null>(null);
  const [reason, setReason] = useState('');
  const [allocations, setAllocations] = useState<Record<string, string>>({});
  const [proof, setProof] = useState<{ paymentId: string; url: string } | null>(null);
  const [proofError, setProofError] = useState<string | null>(null);
  const [proofLoading, setProofLoading] = useState(false);
  const proofUrlRef = useRef<string | null>(null);
  const proofRequestRef = useRef(0);
  const selectedPaymentRef = useRef<string | null>(null);

  const clearProof = useCallback(() => {
    proofRequestRef.current += 1;
    if (proofUrlRef.current) URL.revokeObjectURL(proofUrlRef.current);
    proofUrlRef.current = null;
    setProof(null);
    setProofError(null);
    setProofLoading(false);
  }, []);

  const selectPayment = useCallback((paymentId: string) => {
    selectedPaymentRef.current = paymentId;
    clearProof();
    setSelectedId(paymentId);
  }, [clearProof]);

  const closePayment = useCallback(() => {
    selectedPaymentRef.current = null;
    clearProof();
    setSelectedId(null);
  }, [clearProof]);

  const closeReason = useCallback(() => {
    setReason('');
    setReasonMode(null);
  }, []);

  useEffect(() => () => clearProof(), [clearProof]);
  useEffect(() => { setPage(1); }, [search, status, method, from, to, businessIdParam]);

  const filters = { page, per_page: 20, business_id: businessIdParam, search: search || undefined, status: status || undefined, payment_method: method || undefined, submitted_from: from || undefined, submitted_to: to || undefined };
  const list = useQuery({ queryKey: ['finance-payments', filters], queryFn: () => commercialBillingAdminApi.payments(filters) });
  const selected = useQuery({ queryKey: ['finance-payment', selectedId], queryFn: () => commercialBillingAdminApi.payment(selectedId!), enabled: !!selectedId });
  const payment = selected.data;
  const statements = useQuery({
    queryKey: ['finance-payment-statements', payment?.business?.id],
    queryFn: () => loadOutstandingStatements(payment!.business!.id),
    enabled: verifyOpen && !!payment?.business?.id,
  });
  const validation = useMemo(() => payment && statements.data
    ? validateAllocations(payment, statements.data, allocations)
    : { allocations: [], errors: {}, totalMinor: 0, isValid: false }, [payment, statements.data, allocations]);
  const remaining = payment ? payment.amount.minor - validation.totalMinor : 0;

  const invalidate = () => {
    queryClient.invalidateQueries({ queryKey: ['finance-payments'] });
    queryClient.invalidateQueries({ queryKey: ['finance-payment', selectedId] });
    queryClient.invalidateQueries({ queryKey: ['finance-payment-statements'] });
  };
  const verify = useMutation({
    mutationFn: () => commercialBillingAdminApi.verifyPayment(payment!.id, validation.allocations),
    onSuccess: () => { toast.success('Payment verified'); setVerifyOpen(false); invalidate(); },
    onError: (error: Error) => toast.error(error.message),
  });
  const rejectReverse = useMutation({
    mutationFn: () => reasonMode === 'reject'
      ? commercialBillingAdminApi.rejectPayment(payment!.id, reason.trim())
      : commercialBillingAdminApi.reversePayment(payment!.id, reason.trim()),
    onSuccess: () => { toast.success(reasonMode === 'reject' ? 'Payment rejected' : 'Verification reversed'); closeReason(); invalidate(); },
    onError: (error: Error) => toast.error(error.message),
  });

  const viewProof = async () => {
    if (!payment || proofLoading) return;
    const paymentId = payment.id;
    const requestId = ++proofRequestRef.current;
    if (proofUrlRef.current) URL.revokeObjectURL(proofUrlRef.current);
    proofUrlRef.current = null;
    setProof(null);
    setProofError(null);
    setProofLoading(true);
    try {
      const url = URL.createObjectURL(await commercialBillingAdminApi.paymentProof(paymentId));
      if (requestId !== proofRequestRef.current || selectedPaymentRef.current !== paymentId) {
        URL.revokeObjectURL(url);
        return;
      }
      proofUrlRef.current = url;
      setProof({ paymentId, url });
    } catch (error) {
      if (requestId === proofRequestRef.current && selectedPaymentRef.current === paymentId) {
        setProofError(error instanceof Error ? error.message : 'Proof could not be loaded.');
      }
    } finally {
      if (requestId === proofRequestRef.current) setProofLoading(false);
    }
  };

  return <div className="space-y-5">
    <header>
      <p className="text-xs font-bold uppercase tracking-[.18em] text-emerald-600">Platform Finance</p>
      <h1 className="mt-1 text-2xl font-bold text-slate-900">Weekly Payments</h1>
      <p className="mt-1 text-sm text-slate-500" data-testid="weekly-payments-scope">Payments restaurants on legacy weekly billing submit against their weekly bills, for manual verification. Prepaid wallet top-ups are reviewed separately in Wallet Top-ups.</p>
      <p className="mt-3 flex gap-2 rounded-xl border border-amber-200 bg-amber-50 p-3 text-xs text-amber-900"><ShieldCheck className="h-4 w-4 shrink-0" />Submitted proof is evidence only. Verify only after confirming the money in OrderPilot&apos;s receiving account.</p>
    </header>
    {businessIdParam && (
      <div className="flex items-center justify-between rounded-xl border border-blue-200 bg-blue-50 px-4 py-2.5 text-xs text-blue-900">
        <div className="flex items-center gap-2">
          <span className="font-semibold">Filtered for Restaurant ID:</span>
          <code className="rounded bg-blue-100 px-1.5 py-0.5 font-mono">{businessIdParam}</code>
        </div>
        {clearBusinessFilter && (
          <Button
            type="button"
            size="sm"
            variant="ghost"
            onClick={clearBusinessFilter}
            className="h-6 text-xs text-blue-700 hover:bg-blue-100"
          >
            Clear filter
          </Button>
        )}
      </div>
    )}
    <div className="flex flex-wrap gap-2 rounded-2xl border bg-white p-3">
      <div className="relative min-w-52 flex-1"><Search className="absolute left-3 top-3 h-4 w-4 text-slate-400" /><Input aria-label="Search payments" value={search} onChange={event => setSearch(event.target.value)} className="pl-9" placeholder="Restaurant, reference or payment ID" /></div>
      <select aria-label="Filter payment status" value={status} onChange={event => setStatus(event.target.value as CommercialPaymentStatus | '')} className="rounded-xl border px-3 text-sm"><option value="">All statuses</option>{statuses.map(([id, label]) => <option key={id} value={id}>{label}</option>)}</select>
      <select aria-label="Filter payment method" value={method} onChange={event => setMethod(event.target.value as CommercialPaymentMethod | '')} className="rounded-xl border px-3 text-sm"><option value="">All methods</option>{['bank_transfer', 'easypaisa', 'jazzcash', 'raast', 'cash', 'other'].map(value => <option key={value}>{value.replace('_', ' ')}</option>)}</select>
      <Input aria-label="Submitted from" type="date" value={from} onChange={event => setFrom(event.target.value)} className="w-auto" />
      <Input aria-label="Submitted to" type="date" value={to} onChange={event => setTo(event.target.value)} className="w-auto" />
    </div>
    <section className="overflow-x-auto rounded-2xl border bg-white"><table className="min-w-[900px] w-full text-sm"><thead className="bg-slate-50 text-left text-xs text-slate-500"><tr>{['Restaurant', 'Amount', 'Method', 'Reference', 'Submitted', 'Proof', 'Status', 'Action'].map(header => <th className="p-4 font-semibold" key={header}>{header}</th>)}</tr></thead><tbody>
      {list.isLoading ? <tr><td colSpan={8} className="p-8 text-center"><Loader2 className="mx-auto animate-spin" /></td></tr>
        : list.isError ? <tr><td colSpan={8} className="p-8 text-center">Payments could not be loaded.</td></tr>
          : list.data?.data.length ? list.data.data.map(row => <tr key={row.id} className="border-t hover:bg-slate-50"><td className="p-4 font-medium">{row.business?.name || 'Restaurant'}</td><td className="p-4">{money(row.amount)}</td><td className="p-4 capitalize">{row.payment_method.replace('_', ' ')}</td><td className="p-4">{row.external_reference || '—'}</td><td className="p-4 text-xs">{date(row.submitted_at)}</td><td className="p-4">{row.has_proof ? 'Proof attached' : 'No proof'}</td><td className="p-4"><Status value={row.status} /></td><td className="p-4"><Button size="sm" variant="outline" onClick={() => selectPayment(row.id)}>Review</Button></td></tr>)
            : <tr><td colSpan={8} className="p-8 text-center text-slate-500">{status === 'pending_verification' ? 'No payments need checking.' : 'No restaurant payment claims yet.'}</td></tr>}
    </tbody></table></section>
    <div className="flex justify-end gap-2 text-sm"><Button variant="outline" size="sm" disabled={page === 1} onClick={() => setPage(page - 1)}>Previous</Button><span className="py-2">Page {list.data?.meta.current_page || 1} of {list.data?.meta.last_page || 1}</span><Button variant="outline" size="sm" disabled={!list.data || page >= list.data.meta.last_page} onClick={() => setPage(page + 1)}>Next</Button></div>
    <Sheet open={!!selectedId} onOpenChange={open => !open && closePayment()}><SheetContent className="overflow-y-auto"><SheetHeader><SheetTitle>Payment review</SheetTitle><SheetDescription>{payment?.business?.name || 'Loading payment details'}</SheetDescription></SheetHeader>{selected.isLoading ? <Loader2 className="mt-8 animate-spin" /> : payment && <div className="space-y-5 pt-5">
      <div className="grid grid-cols-2 gap-3 text-sm"><Info label="Amount" value={money(payment.amount)} /><Info label="Status" value={statusLabel(payment.status)} /><Info label="Method" value={payment.payment_method.replace('_', ' ')} /><Info label="Reference" value={payment.external_reference || '—'} /><Info label="Submitted" value={date(payment.submitted_at)} /><Info label="Notes" value={payment.notes || 'None'} /></div>
      <PaymentHistory payment={payment} />
      <section><h3 className="font-semibold">Proof</h3>{payment.has_proof ? <div className="mt-2 rounded-xl border p-3 text-sm"><p>{payment.proof?.original_name || 'Payment proof'} · {payment.proof?.file_size_bytes?.toLocaleString()} bytes</p><Button className="mt-2" size="sm" variant="outline" onClick={viewProof} disabled={proofLoading}><Eye className="mr-1 h-4 w-4" />{proofLoading ? 'Loading proof…' : 'View Proof'}</Button>{proofError && <p className="mt-2 text-xs text-rose-600">{proofError}</p>}{proof?.paymentId === payment.id && <div className="mt-3 h-72 overflow-hidden rounded border">{payment.proof?.mime_type === 'application/pdf' ? <iframe title="Payment proof preview" src={proof.url} className="h-full w-full" /> : <img src={proof.url} alt="Payment proof" className="h-full w-full object-contain" />}</div>}<p className="mt-2 text-xs text-amber-700">Evidence only — confirm against the receiving account.</p></div> : <p className="text-sm text-slate-500">No proof attached.</p>}</section>
      <section><h3 className="font-semibold">Applied to bills</h3>{payment.allocations.length ? <div className="mt-2 space-y-2">{payment.allocations.map(allocation => <div key={allocation.id} className="rounded-lg border p-2 text-sm">{allocation.statement_number || 'Weekly bill'} — {money(allocation.amount)} <span className="text-xs text-slate-500">{date(allocation.created_at)}</span></div>)}</div> : <p className="text-sm text-slate-500">No bills applied yet.</p>}{payment.status === 'reversed' && <p className="mt-2 text-xs text-amber-700">This verification was reversed. The original bill allocation remains visible for audit history but no longer counts as payment.</p>}</section>
      {payment.status === 'pending_verification' && <div className="flex gap-2"><Button onClick={() => { setAllocations({}); setVerifyOpen(true); }}>Verify Payment</Button><Button variant="destructive" onClick={() => { setReason(''); setReasonMode('reject'); }}>Reject</Button></div>}
      {payment.status === 'verified' && <Button variant="destructive" onClick={() => { setReason(''); setReasonMode('reverse'); }}>Reverse Verification</Button>}
    </div>}</SheetContent></Sheet>
    <Dialog open={verifyOpen} onOpenChange={setVerifyOpen}><DialogContent className="max-h-[90vh] max-w-2xl overflow-y-auto"><DialogHeader><DialogTitle>Apply payment to bills</DialogTitle><DialogDescription>Allocate the entire payment before verifying it.</DialogDescription></DialogHeader>{payment && <><div className="rounded-xl bg-slate-50 p-3 text-sm"><div>Payment {money(payment.amount)}</div><div>Applied {validation.totalMinor} minor units</div><div className={remaining === 0 ? 'text-emerald-700' : 'text-amber-700'}>Remaining {remaining} minor units</div>{!validation.isValid && <p className="mt-2 text-xs text-amber-700">Payment must be fully applied before verification.</p>}</div>{statements.isLoading ? <Loader2 className="animate-spin" /> : statements.isError ? <p className="text-sm text-rose-600">Outstanding bills could not be loaded. Verification is unavailable.</p> : statements.data?.length ? statements.data.map(statement => <Allocation key={statement.id} statement={statement} value={allocations[statement.id] || ''} error={validation.errors[statement.id]} onChange={value => setAllocations(current => ({ ...current, [statement.id]: value }))} />) : <p className="text-sm text-slate-500">No outstanding finalized bills are available for this restaurant.</p>}<DialogFooter><Button variant="outline" onClick={() => setVerifyOpen(false)}>Cancel</Button><Button disabled={!validation.isValid || statements.isLoading || statements.isError || verify.isPending} onClick={() => verify.mutate()}>Verify Payment</Button></DialogFooter></>}</DialogContent></Dialog>
    <Dialog open={!!reasonMode} onOpenChange={open => !open && closeReason()}><DialogContent><DialogHeader><DialogTitle>{reasonMode === 'reject' ? 'Reject payment' : 'Reverse verification'}</DialogTitle><DialogDescription>{reasonMode === 'reject' ? 'Rejecting does not mark the bill paid. The restaurant will need to submit a new payment claim if necessary.' : 'Reversal removes this payment’s settlement effect but preserves audit history and original allocations.'}</DialogDescription></DialogHeader><label className="text-sm font-medium">Reason<Input value={reason} onChange={event => setReason(event.target.value)} aria-label="Reason" /></label><DialogFooter><Button variant="outline" onClick={closeReason}>Cancel</Button><Button variant="destructive" disabled={!reason.trim() || rejectReverse.isPending} onClick={() => rejectReverse.mutate()}>{reasonMode === 'reject' ? 'Reject payment' : 'Reverse verification'}</Button></DialogFooter></DialogContent></Dialog>
  </div>;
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

function Status({ value }: { value: CommercialPaymentStatus }) { return <Badge variant={value === 'verified' ? 'success' : value === 'pending_verification' ? 'warning' : value === 'reversed' ? 'secondary' : 'danger'}>{statusLabel(value)}</Badge>; }
function Info({ label, value }: { label: string; value: string }) { return <div><p className="text-xs text-slate-500">{label}</p><p className="font-medium capitalize">{value}</p></div>; }
function PaymentHistory({ payment }: { payment: CommercialPayment }) { if (payment.status === 'verified') return <section className="text-sm"><h3 className="font-semibold">Verification history</h3><p>Verified at {date(payment.verified_at)}</p></section>; if (payment.status === 'rejected') return <section className="text-sm"><h3 className="font-semibold">Rejection history</h3><p>Rejected at {date(payment.rejected_at)}</p><p className="text-slate-500">{payment.rejection_reason || 'No reason recorded.'}</p></section>; if (payment.status === 'reversed') return <section className="text-sm"><h3 className="font-semibold">Reversal history</h3><p>Reversed at {date(payment.reversed_at)}</p><p className="text-slate-500">{payment.reversal_reason || 'No reason recorded.'}</p></section>; return null; }
function Allocation({ statement, value, error, onChange }: { statement: Statement; value: string; error?: string; onChange: (value: string) => void }) { return <label className="block rounded-xl border p-3 text-sm"><span className="flex items-center gap-3"><span className="flex-1"><b>{statement.statement_number}</b><br /><span className="text-xs text-slate-500">Due {money(statement.outstanding)} · {statement.due_at ? date(statement.due_at) : 'No due date'}</span></span><Input aria-label={`Amount for ${statement.statement_number}`} inputMode="decimal" value={value} onChange={event => onChange(event.target.value)} className="w-32" /></span>{error && <span className="mt-1 block text-xs text-rose-600">{error}</span>}</label>; }
