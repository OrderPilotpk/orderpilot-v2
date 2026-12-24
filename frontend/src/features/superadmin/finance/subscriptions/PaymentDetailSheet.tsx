import { useCallback, useEffect, useRef, useState } from 'react';
import { useQuery } from '@tanstack/react-query';
import { Eye } from 'lucide-react';
import { superAdminApi } from '../../../../api/superadmin.api';
import { Badge } from '../../../../components/ui/badge';
import { Button } from '../../../../components/ui/button';
import { Sheet, SheetContent, SheetDescription, SheetHeader, SheetTitle } from '../../../../components/ui/sheet';
import { Skeleton } from '../../../../components/ui/skeleton';
import { PlanReasonDialog } from '../plans/PlanReasonDialog';
import { useRestoreFocus } from '../plans/useRestoreFocus';
import { subscriptionApi, useInvoice, usePayment, useSubscriptionMutations } from './subscriptionApi';
import { ageOf, formatDate, formatDateTime, mapSubscriptionError, METHOD_LABEL, money, STATUS_LABEL, STATUS_VARIANT, type SubscriptionErrorInfo } from './subscriptionLogic';
import { useServicingDisabled } from './servicingStore';
import { ActionError, Explain, LiveStatus, SERVICING_OFF_HINT, VerifyDialog } from './SubscriptionUi';
import type { MonthlySubscriptionSummary, SubscriptionPayment } from './subscriptionTypes';

type Action = 'verify' | 'reject' | 'reverse' | null;

function Info({ label, children, testId }: { label: string; children: React.ReactNode; testId?: string }) {
  return (
    <div className="rounded-lg border border-line bg-counter/40 p-3">
      <dt className="text-xs font-medium text-ink-muted">{label}</dt>
      <dd className="mt-0.5 break-words text-sm font-semibold text-ink" data-testid={testId}>{children}</dd>
    </div>
  );
}

/** The proof is fetched through the authenticated streaming endpoint into a blob URL. Storage paths are never shown (the API does not return them). */
function ProofViewer({ payment }: { payment: SubscriptionPayment }) {
  const [url, setUrl] = useState<string | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [loading, setLoading] = useState(false);
  const request = useRef(0);
  const urlRef = useRef<string | null>(null);
  const clear = useCallback(() => { request.current += 1; if (urlRef.current) URL.revokeObjectURL(urlRef.current); urlRef.current = null; setUrl(null); setError(null); setLoading(false); }, []);
  useEffect(() => { clear(); return clear; }, [payment.id, clear]);
  if (!payment.proof) return <p className="text-sm text-ink-muted" data-testid="proof-none">No proof file is attached.</p>;
  const load = async () => {
    const id = ++request.current;
    setLoading(true); setError(null);
    try {
      const next = URL.createObjectURL(await subscriptionApi.proof(payment.id));
      if (id !== request.current) { URL.revokeObjectURL(next); return; }
      if (urlRef.current) URL.revokeObjectURL(urlRef.current);
      urlRef.current = next; setUrl(next);
    } catch (e) {
      if (id === request.current) setError(mapSubscriptionError(e).message);
    } finally {
      if (id === request.current) setLoading(false);
    }
  };
  return (
    <div className="rounded-xl border border-line p-3 text-sm">
      <p className="text-xs text-ink-muted">{payment.proof.mime_type} · {(payment.proof.size_bytes / 1024).toFixed(0)} KB{payment.proof.sha256 ? ` · SHA-256 ${payment.proof.sha256.slice(0, 12)}…` : ''}</p>
      <Button size="sm" variant="outline" className="mt-2" onClick={load} disabled={loading} data-testid="view-proof"><Eye className="mr-1 h-4 w-4" aria-hidden="true" />{loading ? 'Loading proof…' : url ? 'Reload proof' : 'View proof'}</Button>
      {error && <p role="alert" className="mt-2 text-xs text-danger" data-testid="proof-error">{error}</p>}
      {url && (
        <div className="mt-3 h-80 overflow-hidden rounded border border-line" data-testid="proof-preview">
          {payment.proof.mime_type === 'application/pdf' ? <iframe title="Payment proof preview" src={url} className="h-full w-full" /> : <img src={url} alt="Payment proof" className="h-full w-full object-contain" />}
        </div>
      )}
      <p className="mt-2 text-xs text-warning">Evidence only. Confirm against the receiving account.</p>
    </div>
  );
}

/** After a verification: the coverage the restaurant now has, read from the business record (the payment itself carries no period). */
function CoverageResult({ payment }: { payment: SubscriptionPayment }) {
  const invoice = useInvoice(payment.invoice_id);
  const business = useQuery({ queryKey: ['superadmin-business-detail', payment.business_id], queryFn: () => superAdminApi.getBusinessDetail(payment.business_id) });
  const monthly = (business.data as unknown as { plan_access?: { monthly_subscription?: MonthlySubscriptionSummary } } | undefined)?.plan_access?.monthly_subscription;
  return (
    <div className="rounded-lg border border-success/30 bg-success-soft p-3 text-sm text-success" data-testid="period-result" aria-live="polite">
      <p className="font-semibold">Coverage after this payment</p>
      <p data-testid="period-start">Period starts: {formatDate(payment.activated_period?.starts_at ?? invoice.data?.expected_period_start)}</p>
      <p data-testid="period-end">{payment.activated_period?.ends_at ? `Period ends: ${formatDate(payment.activated_period.ends_at)}` : business.isLoading ? 'Loading coverage…' : `Covered until: ${formatDate(monthly?.covered_until)}`}</p>
    </div>
  );
}

interface Props { paymentId: string | null; onClose: () => void; onCloseAutoFocus?: (e: Event) => void }

/** Payment detail: invoice snapshot, accepted plan version, receiving account, proof, and the verify / reject / reverse actions. */
export function PaymentDetailSheet({ paymentId, onClose, onCloseAutoFocus }: Props) {
  const payment = usePayment(paymentId);
  const p = payment.data;
  const invoice = useInvoice(p?.invoice_id);
  const mutations = useSubscriptionMutations();
  const servicingOff = useServicingDisabled();
  const [action, setAction] = useState<Action>(null);
  const [error, setError] = useState<SubscriptionErrorInfo | null>(null);
  const [done, setDone] = useState<string | null>(null);
  const [verifiedId, setVerifiedId] = useState<string | null>(null);
  const dialogFocus = useRestoreFocus('[data-testid="payment-sheet"]');

  useEffect(() => { setAction(null); setError(null); setDone(null); setVerifiedId(null); }, [paymentId]);

  const open = (next: Exclude<Action, null>) => { dialogFocus.remember(); setError(null); setAction(next); };
  const run = async (fn: () => Promise<unknown>, success: string, after?: () => void) => {
    setError(null);
    try { await fn(); setAction(null); setDone(success); after?.(); } catch (e) { setError(mapSubscriptionError(e)); }
  };

  const accounts = (invoice.data?.receiving_accounts ?? []);
  const matching = accounts.filter((a) => a.method === p?.payment_method);
  const shown = matching.length ? matching : accounts;
  const snap = invoice.data?.plan_snapshot;
  const sameVersion = !!p && !!invoice.data && p.accepted_plan_version_id === invoice.data.plan_version_id;

  return (
    <Sheet open={!!paymentId} onOpenChange={(next) => { if (!next && !mutations.verify.isPending) onClose(); }}>
      <SheetContent className="w-full overflow-y-auto sm:max-w-xl lg:max-w-2xl" data-testid="payment-sheet" onCloseAutoFocus={onCloseAutoFocus}>
        <SheetHeader>
          <SheetTitle>Subscription payment</SheetTitle>
          <SheetDescription>{p ? `${p.business_name ?? 'Restaurant'} · Invoice ${p.invoice_number ?? '—'}` : 'Loading payment details'}</SheetDescription>
        </SheetHeader>
        {payment.isLoading && <div className="mt-4 space-y-2" role="status" aria-label="Loading payment"><Skeleton className="h-16 w-full" /><Skeleton className="h-40 w-full" /></div>}
        {payment.isError && <p role="alert" className="mt-4 text-sm text-danger" data-testid="payment-load-error">{mapSubscriptionError(payment.error).message}</p>}
        {p && (
          <div className="mt-4 space-y-5" data-testid="payment-detail">
            <LiveStatus message={done} />
            {done && verifiedId === p.id && <CoverageResult payment={p} />}
            <div className="flex flex-wrap items-center gap-2">
              <Badge variant={STATUS_VARIANT[p.status]} data-testid="payment-status">{STATUS_LABEL[p.status]}</Badge>
              {p.terms_changed && <Badge variant="warning">Plan terms changed since last period</Badge>}
              <span className="text-xs text-ink-muted">Waiting {ageOf(p.submitted_at)}</span>
            </div>
            <dl className="grid grid-cols-1 gap-2 sm:grid-cols-2">
              <Info label="Restaurant">{p.business_name ?? p.business_id}</Info>
              <Info label="Amount submitted" testId="detail-amount">{money(p.amount_minor)}</Info>
              <Info label="Method">{METHOD_LABEL[p.payment_method] ?? p.payment_method}</Info>
              <Info label="Bank reference" testId="detail-reference">{p.external_reference}</Info>
              <Info label="Submitted">{formatDateTime(p.submitted_at)}{p.submitted_by_name ? ` by ${p.submitted_by_name}` : ''}</Info>
              <Info label="Invoice amount">{p.invoice_amount_minor == null ? '—' : money(p.invoice_amount_minor)}</Info>
            </dl>

            <section aria-labelledby="sec-invoice" data-testid="invoice-snapshot">
              <h3 id="sec-invoice" className="text-sm font-semibold text-ink">Invoice</h3>
              {invoice.isLoading ? <Skeleton className="mt-2 h-20 w-full" /> : invoice.data ? (
                <div className="mt-2 rounded-xl border border-line p-3 text-sm">
                  <p><span className="font-semibold">{invoice.data.invoice_number}</span> · {invoice.data.kind} · {invoice.data.status}</p>
                  <p className="text-ink-muted">Issued {formatDate(invoice.data.issued_at)} · Due {formatDate(invoice.data.due_at)} · Invoiced start {formatDate(invoice.data.expected_period_start)}</p>
                  {snap && (
                    <div className="mt-2" data-testid="plan-snapshot">
                      <p className="font-semibold">{snap.name} v{snap.version} · {money(snap.price_minor)} per month</p>
                      <p className="text-xs text-ink-muted">{snap.features.map((f) => f.label).join(', ') || 'No features listed'}</p>
                      {snap.limits.length > 0 && <p className="text-xs text-ink-muted">{snap.limits.map((l) => `${l.label}: ${l.value.toLocaleString('en-PK')}`).join(' · ')}</p>}
                    </div>
                  )}
                </div>
              ) : <p className="mt-2 text-sm text-ink-muted">Invoice details could not be loaded.</p>}
            </section>

            {p.activated_period && (
              <section aria-labelledby="sec-activated" data-testid="activated-period">
                <h3 id="sec-activated" className="text-sm font-semibold text-ink">Coverage this payment activated</h3>
                <p className="mt-1 text-sm text-ink">{formatDate(p.activated_period.starts_at)} to {formatDate(p.activated_period.ends_at)}. This is the period actually created; it can start later than the invoiced start when the payment was late.</p>
              </section>
            )}
            {p.rejection_code === 'cannot_activate' && (
              <div role="status" className="rounded-lg border border-warning/30 bg-warning-soft p-3 text-sm text-warning" data-testid="exception-note">
                <p className="font-semibold">Held as an exception</p>
                <p>This subscription can no longer be activated, so the system rejected the payment and opened an exception that keeps the amount and the bank reference.{p.exception ? ` Exception is ${p.exception.status === 'open' ? 'open' : 'resolved'}.` : ''} Refund it (two administrators), apply it to an open invoice, or dismiss it with a reason from Exceptions and refunds.</p>
              </div>
            )}

            <section aria-labelledby="sec-consent" data-testid="consent">
              <h3 id="sec-consent" className="text-sm font-semibold text-ink">Plan version accepted by the restaurant</h3>
              <p className="mt-1 text-sm text-ink">
                Accepted {money(p.accepted_amount_minor)} per month{snap ? ` for ${snap.name} v${snap.version}` : ''} on {formatDateTime(p.accepted_at)}.
                {invoice.data && (sameVersion && p.accepted_amount_minor === invoice.data.amount_minor
                  ? <span className="ml-1 text-success" data-testid="consent-match">Matches the invoice.</span>
                  : <span className="ml-1 text-danger" data-testid="consent-mismatch">Does not match the invoice.</span>)}
              </p>
            </section>

            <section aria-labelledby="sec-account" data-testid="receiving-account">
              <h3 id="sec-account" className="text-sm font-semibold text-ink">Receiving account to check</h3>
              {shown.length === 0 ? <p className="mt-1 text-sm text-ink-muted">No receiving account was recorded on the invoice.</p> : (
                <ul className="mt-2 space-y-2">
                  {shown.map((a, i) => (
                    <li key={`${a.method}-${i}`} className="rounded-xl border border-line p-3 text-sm">
                      <p className="font-semibold">{a.label || METHOD_LABEL[a.method] || a.method}{a.provider_name ? ` · ${a.provider_name}` : ''}</p>
                      <p className="text-ink-muted">{[a.account_title, a.account_number, a.iban, a.raast_id].filter(Boolean).join(' · ')}</p>
                    </li>
                  ))}
                </ul>
              )}
            </section>

            <section aria-labelledby="sec-proof"><h3 id="sec-proof" className="mb-2 text-sm font-semibold text-ink">Proof</h3><ProofViewer payment={p} /></section>

            <section aria-labelledby="sec-history" data-testid="payment-history">
              <h3 id="sec-history" className="text-sm font-semibold text-ink">History</h3>
              <ul className="mt-1 space-y-1 text-sm text-ink">
                <li>Submitted {formatDateTime(p.submitted_at)}{p.submitted_by_name ? ` by ${p.submitted_by_name}` : ''}</li>
                {p.verified_at && <li>Verified {formatDateTime(p.verified_at)} (received {p.verified_amount_minor == null ? '—' : money(p.verified_amount_minor)})</li>}
                {p.rejected_at && <li>Rejected {formatDateTime(p.rejected_at)}: {p.rejection_code === 'cannot_activate' ? 'by the system, the subscription can no longer be activated' : p.reject_reason}</li>}
                {p.reversed_at && <li>Reversed {formatDateTime(p.reversed_at)}: {p.reverse_reason}</li>}
              </ul>
            </section>

            {servicingOff && <p className="text-xs text-warning" data-testid="actions-disabled-note">{SERVICING_OFF_HINT}</p>}
            {action === null && <ActionError error={error} />}
            <div className="flex flex-wrap gap-2" role="group" aria-label="Payment actions">
              {p.status === 'pending_verification' && (
                <>
                  <Button onClick={() => open('verify')} disabled={servicingOff} title={servicingOff ? SERVICING_OFF_HINT : undefined} data-testid="action-verify">Verify…</Button>
                  <Button variant="destructive" onClick={() => open('reject')} disabled={servicingOff} title={servicingOff ? SERVICING_OFF_HINT : undefined} data-testid="action-reject">Reject…</Button>
                </>
              )}
              {p.status === 'verified' && <Button variant="destructive" onClick={() => open('reverse')} disabled={servicingOff} title={servicingOff ? SERVICING_OFF_HINT : undefined} data-testid="action-reverse">Reverse…</Button>}
            </div>

            <VerifyDialog
              open={action === 'verify'} business={p.business_name ?? 'Restaurant'} invoiceNumber={p.invoice_number} invoiceAmountMinor={p.invoice_amount_minor ?? p.amount_minor}
              reference={p.external_reference} submittedBy={p.submitted_by_name} pending={mutations.verify.isPending} error={action === 'verify' ? error : null}
              onCancel={() => setAction(null)} onCloseAutoFocus={dialogFocus.onCloseAutoFocus}
              onConfirm={(amountMinor) => void run(() => mutations.verify.mutateAsync({ id: p.id, amountMinor }), 'Payment verified. The restaurant is covered.', () => setVerifiedId(p.id))}
            />
            <PlanReasonDialog
              open={action === 'reject'} title="Reject payment" description={`${p.business_name ?? 'Restaurant'} · Invoice ${p.invoice_number ?? '—'} · Reference ${p.external_reference}`} confirmLabel="Reject payment" destructive
              minLength={3} maxLength={500} blockedReason={servicingOff ? SERVICING_OFF_HINT : null} error={action === 'reject' && error ? { message: error.message, items: [] } : null}
              pending={mutations.reject.isPending} onCancel={() => setAction(null)} onCloseAutoFocus={dialogFocus.onCloseAutoFocus} testId="reject-dialog"
              onConfirm={(reason) => void run(() => mutations.reject.mutateAsync({ id: p.id, reason }), 'Payment rejected. The reference is free to use again.')}
            >
              <Explain tone="neutral">The payment will not count and no coverage is created. The bank reference is freed so the restaurant can submit again.</Explain>
            </PlanReasonDialog>
            <PlanReasonDialog
              open={action === 'reverse'} title="Reverse verified payment" description={`${p.business_name ?? 'Restaurant'} · Invoice ${p.invoice_number ?? '—'} · ${money(p.amount_minor)}`} confirmLabel="Reverse payment" destructive
              minLength={3} maxLength={500} blockedReason={servicingOff ? SERVICING_OFF_HINT : null} error={action === 'reverse' && error ? { message: error.message, items: [] } : null}
              pending={mutations.reverse.isPending} onCancel={() => setAction(null)} onCloseAutoFocus={dialogFocus.onCloseAutoFocus} testId="reverse-dialog"
              onConfirm={(reason) => void run(() => mutations.reverse.mutateAsync({ id: p.id, reason }), 'Payment reversed. The paid coverage was voided.')}
            >
              <Explain>
                Reversing voids the coverage this payment created and reopens the same invoice for payment with its original terms. A later invoice that is still unpaid is voided and replaced by a new one once this invoice is settled; a later invoice that is already paid keeps its coverage.
                If a later invoice already has a payment waiting for verification, the reversal is refused until that payment is decided.
                The bank reference stays used. The restaurant may lose its plan access until it pays again. Nothing is refunded here.
              </Explain>
            </PlanReasonDialog>
          </div>
        )}
      </SheetContent>
    </Sheet>
  );
}
