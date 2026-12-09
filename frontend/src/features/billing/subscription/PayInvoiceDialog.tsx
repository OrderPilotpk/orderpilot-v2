import { useEffect, useId, useRef, useState } from 'react';
import { useMutation } from '@tanstack/react-query';
import { AlertCircle, CheckCircle2, FileText, Loader2, UploadCloud, X } from 'lucide-react';
import { Button } from '../../../components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from '../../../components/ui/dialog';
import { Input } from '../../../components/ui/input';
import { TOPUP_PROOF_ACCEPT, formatPkrMinor, validateTopUpProof } from '../../settings/api/walletBillingApi';
import type { CommercialReceivingAccount } from '../../settings/api/commercialBillingApi';
import { describePaymentError, subscriptionBillingApi, type SubscriptionInvoice } from './subscriptionBillingApi';

const METHOD_LABELS: Record<string, string> = { bank_transfer: 'Bank Transfer', easypaisa: 'EasyPaisa', jazzcash: 'JazzCash', raast: 'Raast' };

function newKey(): string {
  if (typeof crypto !== 'undefined' && typeof crypto.randomUUID === 'function') return crypto.randomUUID();
  return `sub_${Date.now()}_${Math.random().toString(36).slice(2, 11)}`;
}
const fileSize = (bytes: number) => (bytes >= 1024 * 1024 ? `${(bytes / 1024 / 1024).toFixed(1)} MB` : `${Math.max(1, Math.round(bytes / 1024))} KB`);

/**
 * Pays one open subscription invoice by a manual transfer: choose where the money went, give the bank reference, attach the proof and
 * confirm the plan, version and amount. It only COLLECTS a claim: coverage starts after OrderPilot verifies the transfer. The
 * Idempotency-Key is generated for each distinct claim and reused only for a retry of that same claim. Rendered for owners only.
 */
export function PayInvoiceDialog({ open, onOpenChange, invoice, accounts, accountsLoading, onSubmitted, onCloseAutoFocus }: {
  open: boolean;
  onOpenChange: (open: boolean) => void;
  invoice: SubscriptionInvoice;
  accounts: CommercialReceivingAccount[];
  accountsLoading?: boolean;
  onSubmitted: () => Promise<void> | void;
  onCloseAutoFocus: (event: Event) => void;
}) {
  const uid = useId();
  const [accountId, setAccountId] = useState('');
  const [reference, setReference] = useState('');
  const [file, setFile] = useState<File | null>(null);
  const [consent, setConsent] = useState(false);
  const [termsAck, setTermsAck] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [done, setDone] = useState(false);
  const fileInput = useRef<HTMLInputElement | null>(null);
  const firstField = useRef<HTMLElement | null>(null);
  const contentRef = useRef<HTMLDivElement | null>(null);
  const keyRef = useRef<{ fingerprint: string; key: string } | null>(null);

  useEffect(() => {
    if (open) {
      setAccountId(''); setReference(''); setFile(null); setConsent(false); setTermsAck(false); setError(null); setDone(false);
      keyRef.current = null;
    }
  }, [open]);

  const selected = accounts.find((a) => a.id === accountId) ?? (accounts.length === 1 ? accounts[0] : undefined);
  const planLabel = `${invoice.plan_name ?? 'Your plan'}${invoice.plan_version ? `, version ${invoice.plan_version}` : ''}`;
  const amountText = formatPkrMinor(invoice.amount_minor);

  const submit = useMutation({
    mutationFn: async () => {
      if (!selected) throw new Error('Choose the account you paid.');
      const ref = reference.trim();
      if (!ref) throw new Error('Enter the transaction reference.');
      const proofError = validateTopUpProof(file);
      if (proofError) throw new Error(proofError);
      if (!consent) throw new Error('Confirm the plan and amount before you submit.');
      if (invoice.terms_changed && !termsAck) throw new Error('Confirm that you accept the changed plan terms.');
      const fingerprint = [invoice.id, selected.id, ref, file!.name, file!.size, invoice.plan_version_id, invoice.amount_minor].join('|');
      if (!keyRef.current || keyRef.current.fingerprint !== fingerprint) keyRef.current = { fingerprint, key: newKey() };
      return subscriptionBillingApi.submitPayment({
        invoiceId: invoice.id, amountMinor: invoice.amount_minor, receivingAccountId: selected.id, reference: ref,
        acceptedPlanVersionId: invoice.plan_version_id, acceptedAmountMinor: invoice.amount_minor,
        termsAcknowledged: invoice.terms_changed ? termsAck : false, proof: file!, idempotencyKey: keyRef.current.key,
      });
    },
    onSuccess: async () => {
      keyRef.current = null;
      setError(null);
      setDone(true);
      await onSubmitted();
    },
    onError: (e) => setError(describePaymentError(e)),
  });

  const onSubmit = (event: React.FormEvent) => {
    event.preventDefault();
    if (submit.isPending) return;
    setError(null);
    submit.mutate();
  };
  // The payment accounts may arrive after the dialog opened. Focus must never be left behind the dialog: it falls back to the dialog
  // itself, and moves to the first account as soon as there is one.
  useEffect(() => {
    if (open && !accountsLoading && contentRef.current && document.activeElement === contentRef.current) firstField.current?.focus();
  }, [open, accountsLoading, accounts.length]);
  const handleOpenChange = (value: boolean) => { if (!value && submit.isPending) return; onOpenChange(value); };

  return (
    <Dialog open={open} onOpenChange={handleOpenChange}>
      <DialogContent
        ref={contentRef}
        tabIndex={-1}
        className="p-0 gap-0 w-full max-w-lg sm:max-w-xl grid-cols-[minmax(0,1fr)] overflow-x-hidden top-auto bottom-0 translate-y-0 rounded-b-none sm:top-[50%] sm:bottom-auto sm:translate-y-[-50%] sm:rounded-2xl max-h-[92dvh]"
        onOpenAutoFocus={(e) => { e.preventDefault(); window.setTimeout(() => (firstField.current ?? contentRef.current)?.focus(), 0); }}
        onCloseAutoFocus={onCloseAutoFocus}
        data-testid="pay-invoice-dialog"
      >
        <form onSubmit={onSubmit} aria-label="Pay subscription invoice" noValidate className="flex flex-col min-h-0 min-w-0">
          <DialogHeader className="p-5 sm:p-6 pb-3 text-left">
            <DialogTitle>{done ? 'Payment submitted' : `Pay invoice ${invoice.invoice_number}`}</DialogTitle>
            <DialogDescription>
              {done ? 'We will confirm your payment after we verify it.' : 'Send the transfer from your own bank or mobile money app, then tell us about it. Your plan period starts after OrderPilot verifies the payment.'}
            </DialogDescription>
          </DialogHeader>

          <div className="px-5 sm:px-6 pb-4 space-y-4 overflow-y-auto min-h-0 min-w-0">
            {done ? (
              <div className="py-4 text-center space-y-3" data-testid="pay-invoice-done" role="status" aria-live="polite">
                <span className="mx-auto flex h-12 w-12 items-center justify-center rounded-full bg-accent-soft text-accent"><CheckCircle2 className="w-6 h-6" aria-hidden="true" /></span>
                <p className="text-base font-semibold text-ink">Payment submitted. It is waiting to be verified.</p>
                <p className="text-sm text-ink-muted">Your plan period has not changed yet. It starts only after OrderPilot verifies the transfer.</p>
              </div>
            ) : (
              <>
                <dl className="grid grid-cols-2 gap-3 rounded-xl bg-counter border border-line p-3 text-sm">
                  <div><dt className="text-xs text-ink-muted">Amount to send</dt><dd className="font-semibold text-ink tabular-nums" data-testid="pay-amount">{amountText}</dd></div>
                  <div><dt className="text-xs text-ink-muted">Plan</dt><dd className="font-semibold text-ink" data-testid="pay-plan">{planLabel}</dd></div>
                </dl>

                {invoice.terms_changed && (
                  <div role="note" className="flex items-start gap-2 text-sm rounded-xl border border-warning/30 bg-warning-soft text-ink p-3" data-testid="terms-changed-notice">
                    <AlertCircle className="w-4 h-4 shrink-0 mt-0.5 text-warning" aria-hidden="true" />
                    <span>The plan terms on this invoice are different from your previous invoice. Please read the plan name, version and amount above before you pay.</span>
                  </div>
                )}

                <fieldset className="space-y-2">
                  <legend className="text-sm font-medium text-ink">Which account did you pay?</legend>
                  {accountsLoading && <p className="text-sm text-ink-muted" role="status">Loading payment details...</p>}
                  {!accountsLoading && accounts.length === 0 && (
                    <p className="text-sm text-ink-muted rounded-xl border border-line p-3" data-testid="no-accounts">Payment details are not available right now. Please try again later or contact OrderPilot support.</p>
                  )}
                  <div className="space-y-2" data-testid="receiving-accounts">
                    {accounts.map((a, i) => {
                      const on = selected?.id === a.id;
                      return (
                        <label key={a.id} className={`block rounded-xl border p-3 cursor-pointer focus-within:ring-2 focus-within:ring-accent/30 ${on ? 'border-accent bg-accent-soft' : 'border-line bg-paper hover:bg-counter'}`}>
                          <span className="flex items-start gap-3">
                            <input
                              ref={i === 0 ? (el) => { firstField.current = el; } : undefined}
                              type="radio" name={`${uid}-account`} value={a.id} checked={on} onChange={() => setAccountId(a.id)} className="mt-1"
                            />
                            <span className="min-w-0 text-sm">
                              <span className="block font-semibold text-ink">{METHOD_LABELS[a.method] ?? a.method}{a.provider_name ? ` · ${a.provider_name}` : ''}</span>
                              <span className="block text-ink">{a.account_title}</span>
                              {a.account_number && <span className="block text-ink-muted break-all">Account number: {a.account_number}</span>}
                              {a.iban && <span className="block text-ink-muted break-all">IBAN: {a.iban}</span>}
                              {a.raast_id && <span className="block text-ink-muted break-all">Raast ID: {a.raast_id}</span>}
                              {a.instructions && <span className="block text-xs text-ink-muted mt-1">{a.instructions}</span>}
                            </span>
                          </span>
                        </label>
                      );
                    })}
                  </div>
                </fieldset>

                <div>
                  <label htmlFor={`${uid}-ref`} className="block text-sm font-medium text-ink mb-1.5">Transaction reference</label>
                  <Input id={`${uid}-ref`} value={reference} onChange={(e) => setReference(e.target.value)} maxLength={120} placeholder="From your payment receipt" className="h-11" autoComplete="off" />
                </div>

                <div>
                  <p id={`${uid}-proof-label`} className="text-sm font-medium text-ink mb-1.5">Payment proof</p>
                  <input
                    ref={fileInput} type="file" accept={TOPUP_PROOF_ACCEPT} aria-labelledby={`${uid}-proof-label`} data-testid="proof-input"
                    onChange={(e) => { setFile(e.target.files?.[0] ?? null); setError(null); }} className="sr-only" tabIndex={-1}
                  />
                  {file ? (
                    <div className="flex items-center gap-3 rounded-xl border border-line p-3" data-testid="proof-file">
                      <span className="rounded-lg bg-accent-soft text-accent p-2" aria-hidden="true"><FileText className="w-4 h-4" /></span>
                      <div className="min-w-0 flex-1">
                        <p className="text-sm font-medium text-ink truncate">{file.name}</p>
                        <p className="text-xs text-ink-muted">{fileSize(file.size)}</p>
                      </div>
                      <Button type="button" variant="outline" size="sm" onClick={() => fileInput.current?.click()}>Replace</Button>
                      <Button type="button" variant="ghost" size="sm" aria-label="Remove payment proof" onClick={() => { setFile(null); if (fileInput.current) fileInput.current.value = ''; }}><X className="w-4 h-4" aria-hidden="true" /></Button>
                    </div>
                  ) : (
                    <button
                      type="button" onClick={() => fileInput.current?.click()} data-testid="proof-dropzone"
                      className="w-full rounded-xl border-2 border-dashed border-line-strong px-4 py-6 text-center hover:bg-counter focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-accent/30"
                    >
                      <UploadCloud className="w-6 h-6 mx-auto text-ink-subtle" aria-hidden="true" />
                      <span className="block text-sm font-medium text-ink mt-2">Choose your receipt or screenshot</span>
                      <span className="block text-xs text-ink-muted mt-1">JPG, PNG, WebP or PDF, up to 10 MB</span>
                    </button>
                  )}
                </div>

                <div className="space-y-2.5 rounded-xl border border-line p-3">
                  <label className="flex items-start gap-3 text-sm text-ink cursor-pointer">
                    <input type="checkbox" checked={consent} onChange={(e) => setConsent(e.target.checked)} className="mt-1" data-testid="consent" />
                    <span>I confirm I paid <strong className="tabular-nums">{amountText}</strong> for the <strong>{planLabel}</strong> plan.</span>
                  </label>
                  {invoice.terms_changed && (
                    <label className="flex items-start gap-3 text-sm text-ink cursor-pointer">
                      <input type="checkbox" checked={termsAck} onChange={(e) => setTermsAck(e.target.checked)} className="mt-1" data-testid="terms-ack" />
                      <span>I have read the changed plan terms and accept them.</span>
                    </label>
                  )}
                </div>
              </>
            )}

            {error && (
              <div role="alert" className="flex items-start gap-2 text-sm rounded-xl border border-danger/30 bg-danger-soft text-danger p-3" data-testid="pay-error">
                <AlertCircle className="w-4 h-4 shrink-0 mt-0.5" aria-hidden="true" /><span>{error}</span>
              </div>
            )}
          </div>

          <div className="flex flex-col-reverse sm:flex-row sm:items-center sm:justify-end gap-2 border-t border-line p-4 sm:px-6">
            {done ? (
              <Button type="button" className="min-h-11" onClick={() => onOpenChange(false)}>Done</Button>
            ) : (
              <>
                <Button type="button" variant="outline" className="min-h-11" onClick={() => onOpenChange(false)} disabled={submit.isPending}>Cancel</Button>
                <Button type="submit" className="min-h-11" disabled={submit.isPending || accounts.length === 0} data-testid="pay-submit">
                  {submit.isPending && <Loader2 className="w-4 h-4 mr-1.5 animate-spin" aria-hidden="true" />}
                  Submit payment
                </Button>
              </>
            )}
          </div>
        </form>
      </DialogContent>
    </Dialog>
  );
}
