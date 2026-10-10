import { useMemo, useState } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { AlertCircle, Calendar, CheckCircle2, CreditCard, Eye, FileText, Loader2, ShieldAlert, Upload, Wallet } from 'lucide-react';
import { Button } from '../../../components/ui/button';
import { Card, CardContent } from '../../../components/ui/card';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '../../../components/ui/dialog';
import { Input } from '../../../components/ui/input';
import { Sheet, SheetContent, SheetDescription, SheetHeader, SheetTitle } from '../../../components/ui/sheet';
import { Badge } from '../../../components/ui/badge';
import { useWorkspaceStore } from '../../../store/workspace.store';
import { parsePkrToMinor } from '../../superadmin/api/subscriptionBillingAdminApi';
import {
  subscriptionBillingApi,
  type SubscriptionBillingOverview,
  type SubscriptionInvoice,
  type SubscriptionPayment,
  type SubscriptionPaymentMethod,
  type SubscriptionPaymentStatus,
} from '../../../api/subscription-billing.api';

const money = (minor = 0, currency = 'PKR') => new Intl.NumberFormat('en-PK', { style: 'currency', currency }).format(minor / 100);
const date = (value: string | null) => value ? new Intl.DateTimeFormat('en-PK', { dateStyle: 'medium' }).format(new Date(value)) : 'Not available';
const idempotency = () => typeof crypto !== 'undefined' && crypto.randomUUID ? crypto.randomUUID() : `subscription_${Date.now()}_${Math.random().toString(36).slice(2)}`;
const statusStyle: Record<string, 'success' | 'warning' | 'danger' | 'secondary'> = { verified: 'success', paid: 'success', pending_verification: 'warning', partial: 'warning', rejected: 'danger', reversed: 'secondary', unpaid: 'danger', void: 'secondary' };
const statusText: Record<string, string> = { pending_verification: 'Submitted for verification', verified: 'Verified', rejected: 'Rejected', reversed: 'Reversed', trialing: 'Trial active', active: 'Active', grace_period: 'Grace period', suspended: 'Suspended', cancelled: 'Cancelled' };
const words = (value: string) => value.replace(/_/g, ' ');
const methodLabel: Record<SubscriptionPaymentMethod, string> = { bank_transfer: 'Bank Transfer', raast: 'Raast', easypaisa: 'EasyPaisa', jazzcash: 'JazzCash' };

function Status({ value }: { value: string }) { return <Badge variant={statusStyle[value] ?? 'secondary'}>{statusText[value] ?? words(value)}</Badge>; }

export function MonthlyBillingSettings({ overview }: { overview: SubscriptionBillingOverview }) {
  const { currentWorkspace } = useWorkspaceStore();
  const cache = useQueryClient();
  const [tab, setTab] = useState<'invoices' | 'payments'>('invoices');
  const [invoicePage, setInvoicePage] = useState(1);
  const [invoiceStatus, setInvoiceStatus] = useState('');
  const [paymentPage, setPaymentPage] = useState(1);
  const [paymentStatus, setPaymentStatus] = useState<SubscriptionPaymentStatus | ''>('');
  const [selectedInvoice, setSelectedInvoice] = useState<string | null>(null);
  const [paymentDialog, setPaymentDialog] = useState(false);
  const [amount, setAmount] = useState('');
  const [method, setMethod] = useState<SubscriptionPaymentMethod>('bank_transfer');
  const [reference, setReference] = useState('');
  const [notes, setNotes] = useState('');
  const [proof, setProof] = useState<File | null>(null);
  const [createdPayment, setCreatedPayment] = useState<string | null>(null);
  const [recoveringExistingPayment, setRecoveringExistingPayment] = useState(false);
  const [key, setKey] = useState(idempotency);
  const [paymentError, setPaymentError] = useState<string | null>(null);
  const businessId = currentWorkspace.id;
  const subscription = overview.subscription;
  const currency = overview.currency ?? subscription?.plan?.currency ?? 'PKR';

  const invoices = useQuery({ queryKey: ['subscription-invoices', businessId, invoicePage, invoiceStatus], queryFn: () => subscriptionBillingApi.invoices(invoicePage, { collection_status: invoiceStatus || undefined }), enabled: Boolean(businessId) && tab === 'invoices' });
  const payments = useQuery({ queryKey: ['subscription-payments', businessId, paymentPage, paymentStatus], queryFn: () => subscriptionBillingApi.payments(paymentPage, paymentStatus || undefined), enabled: Boolean(businessId) && tab === 'payments' });
  const invoice = useQuery({ queryKey: ['subscription-invoice', businessId, selectedInvoice], queryFn: () => subscriptionBillingApi.invoice(selectedInvoice as string), enabled: Boolean(selectedInvoice) });
  const accounts = useQuery({ queryKey: ['subscription-receiving-accounts', businessId], queryFn: subscriptionBillingApi.receivingAccounts, enabled: Boolean(businessId) && paymentDialog });

  const refresh = () => cache.invalidateQueries({ queryKey: ['subscription-billing-overview', businessId] });
  const submit = useMutation({
    mutationFn: async () => {
      const minor = parsePkrToMinor(amount);
      if (minor === null || minor <= 0) throw new Error('Enter a valid payment amount greater than zero.');
      const payment = await subscriptionBillingApi.submitPayment({ amount_minor: minor, currency, payment_method: method, external_reference: reference.trim() || null, notes: notes.trim() || null, idempotency_key: key });
      setCreatedPayment(payment.id);
      if (proof) {
        try {
          await subscriptionBillingApi.uploadPaymentProof(payment.id, proof);
        } catch (proofErr) {
          throw new Error(`Payment submitted for verification, but receipt upload failed: ${proofErr instanceof Error ? proofErr.message : 'Upload failed'}. You can retry uploading the receipt.`);
        }
      }
      return payment;
    },
    onSuccess: () => { setPaymentDialog(false); setCreatedPayment(null); setRecoveringExistingPayment(false); refresh(); cache.invalidateQueries({ queryKey: ['subscription-payments', businessId] }); cache.invalidateQueries({ queryKey: ['subscription-invoices', businessId] }); },
    onError: (error) => { setPaymentError(error instanceof Error ? error.message : 'Payment submission could not be completed.'); },
  });
  const retryProof = useMutation({ mutationFn: () => { if (!createdPayment || !proof) throw new Error('Choose the receipt file to retry.'); return subscriptionBillingApi.uploadPaymentProof(createdPayment, proof); }, onSuccess: () => { setPaymentDialog(false); setCreatedPayment(null); setRecoveringExistingPayment(false); refresh(); cache.invalidateQueries({ queryKey: ['subscription-payments', businessId] }); }, onError: (error) => setPaymentError(error instanceof Error ? error.message : 'Receipt upload failed.') });

  const notices = useMemo(() => {
    const rows: Array<{ tone: 'amber' | 'red'; title: string; body: string }> = [];
    if (!overview.access.new_managed_orders_allowed || !overview.access.ai_automation_allowed) {
      rows.push({
        tone: 'red',
        title: 'Operational access restricted',
        body: overview.access.restriction_reason ? words(overview.access.restriction_reason) : 'Service access is currently restricted based on your Monthly subscription account state.',
      });
    }
    if (subscription?.status === 'grace_period') {
      rows.push({
        tone: 'amber',
        title: 'Grace recovery period',
        body: `Payment collection deadline is ${date(subscription.grace_ends_at)}. Grace period does not grant extra operational access; service access requires active trial or verified paid coverage.`,
      });
    }
    if (subscription?.status === 'suspended') {
      rows.push({
        tone: 'red',
        title: 'Subscription is suspended',
        body: 'Existing records and billing recovery remain available. New managed orders and AI automation may be restricted.',
      });
    }
    if (subscription?.cancel_at_period_end) {
      rows.push({
        tone: 'amber',
        title: 'Cancellation scheduled',
        body: `Subscription cancellation is scheduled for ${date(subscription.current_period_end)}. Cancellation does not override unpaid-access restrictions; service access requires verified payment coverage.`,
      });
    }
    return rows;
  }, [overview.access, subscription]);

  const openPayment = () => { setAmount(''); setMethod('bank_transfer'); setReference(''); setNotes(''); setProof(null); setCreatedPayment(null); setRecoveringExistingPayment(false); setPaymentError(null); setKey(idempotency()); setPaymentDialog(true); };
  const recoverPaymentProof = (paymentId: string) => { setProof(null); setPaymentError(null); setRecoveringExistingPayment(true); setCreatedPayment(paymentId); setPaymentDialog(true); };

  const handleProofSelection = (file: File | null) => {
    if (!file) {
      setProof(null);
      return;
    }
    const allowedTypes = ['image/jpeg', 'image/png', 'image/webp', 'application/pdf'];
    if (!allowedTypes.includes(file.type)) {
      setPaymentError('Invalid receipt file type. Please upload a JPEG, PNG, WebP image or PDF document.');
      setProof(null);
      return;
    }
    if (file.size > 10 * 1024 * 1024) {
      setPaymentError('Receipt file size exceeds the 10 MB limit.');
      setProof(null);
      return;
    }
    setPaymentError(null);
    setProof(file);
  };

  return <div className="space-y-6" aria-label="Monthly subscription billing">
    <header className="rounded-2xl border border-slate-200 bg-white p-5 shadow-xs sm:p-6">
      <div className="flex flex-col justify-between gap-4 sm:flex-row sm:items-start">
        <div><div className="inline-flex items-center gap-2 rounded-md bg-indigo-50 px-2.5 py-1 text-xs font-semibold text-indigo-700"><Wallet className="h-3.5 w-3.5" />Monthly subscription</div><h1 className="mt-2 text-2xl font-bold tracking-tight text-slate-900">OrderPilot Billing</h1><p className="mt-1 text-sm text-slate-500">Your plan, invoices and payment verification in one place.</p></div>
        <div className="flex flex-col items-start gap-2 sm:items-end"><Status value={subscription?.status ?? 'unclassified'} /><Button onClick={openPayment} disabled={!overview.payment_submission.eligible} className="gap-2"><CreditCard className="h-4 w-4" />Submit payment</Button></div>
      </div>
      {!overview.payment_submission.eligible && overview.payment_submission.reason_code && <p className="mt-4 text-xs text-slate-500">Payment submission is unavailable: {words(overview.payment_submission.reason_code).toLowerCase()}.</p>}
    </header>

    {notices.map((notice) => <div key={notice.title} className={`flex gap-3 rounded-xl border p-4 ${notice.tone === 'red' ? 'border-red-200 bg-red-50 text-red-800' : 'border-amber-200 bg-amber-50 text-amber-800'}`}><ShieldAlert className="mt-0.5 h-5 w-5 shrink-0" /><div><p className="text-sm font-bold">{notice.title}</p><p className="mt-0.5 text-xs">{notice.body}</p></div></div>)}

    <div className="grid gap-4 md:grid-cols-2 xl:grid-cols-4">
      <Metric title="Current plan" value={subscription?.plan?.name ?? 'Plan not configured'} detail={subscription?.plan ? `${money(subscription.plan.price_minor, subscription.plan.currency)} / month` : 'No active Monthly subscription'} />
      <Metric title="Outstanding" value={money(overview.outstanding_minor, currency)} detail={overview.outstanding_minor > 0 ? 'Payment is subject to verification' : 'No outstanding balance'} />
      <Metric title="Billing period" value={date(subscription?.current_period_start ?? null)} detail={`Ends ${date(subscription?.current_period_end ?? null)}`} />
      <Metric title={subscription?.status === 'trialing' ? 'Trial ends' : 'Next payment due'} value={date(subscription?.status === 'trialing' ? subscription.trial_ends_at : overview.next_payment_due_at)} detail={subscription?.status === 'trialing' ? 'Trial starts after approval' : 'Server-calculated due date'} />
    </div>

    <Card className="border-slate-200 shadow-xs"><CardContent className="p-0"><div className="flex border-b border-slate-100"><button onClick={() => setTab('invoices')} className={`px-5 py-3 text-sm font-semibold ${tab === 'invoices' ? 'border-b-2 border-[#16A34A] text-[#15803D]' : 'text-slate-500'}`}>Invoices</button><button onClick={() => setTab('payments')} className={`px-5 py-3 text-sm font-semibold ${tab === 'payments' ? 'border-b-2 border-[#16A34A] text-[#15803D]' : 'text-slate-500'}`}>Payments</button></div>
      {tab === 'invoices' ? <InvoiceList query={invoices} status={invoiceStatus} onStatus={setInvoiceStatus} onSelect={setSelectedInvoice} currency={currency} page={invoicePage} onPage={setInvoicePage} /> : <PaymentList query={payments} status={paymentStatus} onStatus={setPaymentStatus} currency={currency} page={paymentPage} onPage={setPaymentPage} onRecoverProof={recoverPaymentProof} />}
    </CardContent></Card>

    <Sheet open={Boolean(selectedInvoice)} onOpenChange={(open) => !open && setSelectedInvoice(null)}><SheetContent className="overflow-y-auto sm:max-w-lg"><SheetHeader><SheetTitle>Invoice details</SheetTitle><SheetDescription>Issued pricing and plan details are immutable.</SheetDescription></SheetHeader>{invoice.isLoading ? <Loader2 className="m-8 h-6 w-6 animate-spin" /> : invoice.data && <InvoiceDetail invoice={invoice.data} />}</SheetContent></Sheet>
    <PaymentDialog open={paymentDialog} onOpenChange={setPaymentDialog} accounts={accounts.data ?? []} accountsLoading={accounts.isLoading} amount={amount} setAmount={setAmount} method={method} setMethod={setMethod} reference={reference} setReference={setReference} notes={notes} setNotes={setNotes} proof={proof} handleFileChange={handleProofSelection} error={paymentError} createdPayment={createdPayment} recovery={recoveringExistingPayment} pending={submit.isPending || retryProof.isPending} onSubmit={() => { setPaymentError(null); submit.mutate(); }} onRetry={() => { setPaymentError(null); retryProof.mutate(); }} />
  </div>;
}

function Metric({ title, value, detail }: { title: string; value: string; detail: string }) { return <Card className="border-slate-200 shadow-xs"><CardContent className="p-4"><p className="text-xs font-semibold uppercase tracking-wide text-slate-500">{title}</p><p className="mt-2 text-lg font-bold text-slate-900">{value}</p><p className="mt-1 text-xs text-slate-500">{detail}</p></CardContent></Card>; }

function InvoiceList({ query, status, onStatus, onSelect, currency, page, onPage }: any) { const data = query.data; return <section className="p-4"><div className="mb-4 flex flex-wrap items-center justify-between gap-2"><p className="text-sm text-slate-500">Monthly invoices only</p><select aria-label="Invoice status" value={status} onChange={(e) => { onStatus(e.target.value); onPage(1); }} className="rounded-lg border border-slate-200 bg-white px-3 py-2 text-xs"><option value="">All statuses</option><option value="unpaid">Unpaid</option><option value="partial">Partially paid</option><option value="paid">Paid</option></select></div>{query.isLoading ? <Loading /> : query.isError ? <ErrorState /> : data?.data.length ? <><div className="space-y-2">{data.data.map((row: SubscriptionInvoice) => <button key={row.id} onClick={() => onSelect(row.id)} className="grid w-full grid-cols-2 gap-2 rounded-xl border border-slate-100 p-3 text-left transition hover:border-slate-300 sm:grid-cols-5"><span className="font-semibold text-slate-900">{row.invoice_number}</span><span className="text-xs text-slate-500">{date(row.period_start)} – {date(row.period_end)}</span><span className="text-xs text-slate-600">{money(row.final_payable_minor, row.currency)}</span><span className="text-xs text-slate-600">Paid {money(row.settled_minor, row.currency)}</span><span className="justify-self-start"><Status value={row.collection_status} /></span></button>)}</div><Pager page={page} meta={data.meta} onPage={onPage} /></> : <Empty icon={<FileText />} title="No Monthly invoices yet" body="Invoices will appear here once your trial or billing period is issued." />}</section>; }
function PaymentList({ query, status, onStatus, currency, page, onPage, onRecoverProof }: any) { const [proofError, setProofError] = useState<string | null>(null); const showProof = async (payment: SubscriptionPayment) => { try { const blob = await subscriptionBillingApi.paymentProof(payment.id); const url = URL.createObjectURL(blob); window.open(url, '_blank', 'noopener,noreferrer'); window.setTimeout(() => URL.revokeObjectURL(url), 60_000); } catch { setProofError('Receipt proof could not be loaded.'); } }; const data = query.data; return <section className="p-4"><div className="mb-4 flex flex-wrap items-center justify-between gap-2"><p className="text-sm text-slate-500">Submitted payments require SuperAdmin verification.</p><select aria-label="Payment status" value={status} onChange={(e) => { onStatus(e.target.value); onPage(1); }} className="rounded-lg border border-slate-200 bg-white px-3 py-2 text-xs"><option value="">All statuses</option><option value="pending_verification">Pending verification</option><option value="verified">Verified</option><option value="rejected">Rejected</option><option value="reversed">Reversed</option></select></div>{proofError && <p className="mb-3 text-xs text-red-600">{proofError}</p>}{query.isLoading ? <Loading /> : query.isError ? <ErrorState /> : data?.data.length ? <><div className="space-y-2">{data.data.map((row: SubscriptionPayment) => <div key={row.id} className="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-slate-100 p-3"><div><p className="font-semibold text-slate-900">{money(row.amount_minor, row.currency || currency)}</p><p className="text-xs text-slate-500">{methodLabel[row.payment_method]} · {row.external_reference || 'No reference'}</p></div><div className="flex items-center gap-2"><Status value={row.status} />{row.has_proof && <Button variant="outline" size="sm" onClick={() => showProof(row)} className="gap-1"><Eye className="h-3.5 w-3.5" />View receipt</Button>}{row.status === 'pending_verification' && !row.has_proof && <Button variant="outline" size="sm" onClick={() => onRecoverProof(row.id)} className="gap-1"><Upload className="h-3.5 w-3.5" />Upload receipt</Button>}</div></div>)}</div><Pager page={page} meta={data.meta} onPage={onPage} /></> : <Empty icon={<CreditCard />} title="No payments submitted" body="Submit a payment after using the approved receiving-account instructions." />}</section>; }
function InvoiceDetail({ invoice }: { invoice: SubscriptionInvoice }) { return <div className="mt-6 space-y-4"><div className="flex items-center justify-between"><div><p className="font-bold">{invoice.invoice_number}</p><p className="text-xs text-slate-500">{date(invoice.period_start)} – {date(invoice.period_end)}</p></div><Status value={invoice.collection_status} /></div><div className="grid grid-cols-2 gap-3 rounded-xl bg-slate-50 p-4 text-sm"><span>Invoice amount</span><strong>{money(invoice.final_payable_minor, invoice.currency)}</strong><span>Paid</span><strong>{money(invoice.settled_minor, invoice.currency)}</strong><span>Outstanding</span><strong>{money(invoice.outstanding_minor, invoice.currency)}</strong><span>Issued</span><strong>{date(invoice.issued_at)}</strong></div><div><p className="text-xs font-bold uppercase text-slate-500">Plan snapshot</p><pre className="mt-2 overflow-auto rounded-lg bg-slate-950 p-3 text-xs text-slate-100">{JSON.stringify(invoice.plan_snapshot ?? {}, null, 2)}</pre></div></div>; }
function Pager({ page, meta, onPage }: { page: number; meta: any; onPage: (next: number) => void }) { return <div className="mt-4 flex items-center justify-between text-xs text-slate-500"><span>Page {meta.current_page} of {meta.last_page} · {meta.total} total</span><div className="flex gap-2"><Button variant="outline" size="sm" disabled={page <= 1} onClick={() => onPage(page - 1)}>Previous</Button><Button variant="outline" size="sm" disabled={page >= meta.last_page} onClick={() => onPage(page + 1)}>Next</Button></div></div>; }
function Loading() { return <div className="flex justify-center p-10"><Loader2 className="h-6 w-6 animate-spin text-slate-400" /></div>; }
function ErrorState() { return <div className="flex items-center gap-2 rounded-xl bg-red-50 p-4 text-sm text-red-700"><AlertCircle className="h-4 w-4" />Unable to load this billing data. Please retry.</div>; }
function Empty({ icon, title, body }: { icon: React.ReactNode; title: string; body: string }) { return <div className="py-10 text-center text-slate-500"><div className="mx-auto mb-3 flex h-10 w-10 items-center justify-center rounded-full bg-slate-100">{icon}</div><p className="font-semibold text-slate-700">{title}</p><p className="mx-auto mt-1 max-w-sm text-xs">{body}</p></div>; }
function PaymentDialog({ open, onOpenChange, accounts, accountsLoading, amount, setAmount, method, setMethod, reference, setReference, notes, setNotes, proof, handleFileChange, error, createdPayment, recovery, pending, onSubmit, onRetry }: any) { return <Dialog open={open} onOpenChange={onOpenChange}><DialogContent><DialogHeader><DialogTitle>{recovery ? 'Upload payment receipt' : 'Submit Monthly payment'}</DialogTitle><DialogDescription>{recovery ? 'Attach the missing receipt to this existing pending payment. No second payment will be created.' : 'Use an approved OrderPilot receiving account. Submission does not settle an invoice until it is verified.'}</DialogDescription></DialogHeader><div className="space-y-4">{!recovery && <><div className="rounded-xl bg-slate-50 p-3 text-xs text-slate-600">{accountsLoading ? 'Loading payment instructions…' : accounts.length ? accounts.map((a: any) => <p key={`${a.method}-${a.label}`}><strong>{a.label}</strong>: {a.instructions || a.account_number || a.iban || a.raast_id || a.provider_name}</p>) : 'No approved receiving accounts are available yet.'}</div><label className="block text-sm font-medium">Amount (PKR)<Input inputMode="decimal" value={amount} onChange={(e) => setAmount(e.target.value)} placeholder="0.00" /></label><label className="block text-sm font-medium">Method<select className="mt-1 h-10 w-full rounded-md border border-slate-200 bg-white px-3" value={method} onChange={(e) => setMethod(e.target.value)}>{Object.entries(methodLabel).map(([value, label]) => <option key={value} value={value}>{label}</option>)}</select></label><label className="block text-sm font-medium">Reference (optional)<Input value={reference} onChange={(e) => setReference(e.target.value)} /></label><label className="block text-sm font-medium">Note (optional)<Input value={notes} onChange={(e) => setNotes(e.target.value)} /></label></>}<label className="block text-sm font-medium">Receipt proof {recovery ? '' : '(optional)'}<Input type="file" accept="image/jpeg,image/png,image/webp,application/pdf" onChange={(e) => handleFileChange(e.target.files?.[0] ?? null)} /><span className="mt-1 block text-xs text-slate-500">JPEG, PNG, WebP or PDF, up to 10 MB.</span></label>{error && <p className="text-sm text-red-600">{recovery ? error : createdPayment ? `Payment was submitted for verification. ${error}` : error}</p>}</div><DialogFooter>{createdPayment ? <Button onClick={onRetry} disabled={!proof || pending} className="gap-2"><Upload className="h-4 w-4" />Retry receipt upload</Button> : <Button onClick={onSubmit} disabled={pending || accountsLoading || accounts.length === 0} className="gap-2">{pending && <Loader2 className="h-4 w-4 animate-spin" />}Submit for verification</Button>}</DialogFooter></DialogContent></Dialog>; }
