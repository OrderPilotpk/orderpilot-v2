import { useEffect, useRef, useState, type DragEvent } from 'react';
import { useMutation } from '@tanstack/react-query';
import { AlertCircle, ArrowLeft, Check, CheckCircle2, Copy, FileText, Loader2, UploadCloud, X } from 'lucide-react';
import { Button } from '../../../components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from '../../../components/ui/dialog';
import { Input } from '../../../components/ui/input';
import { TOPUP_MAX_MINOR, TOPUP_PROOF_ACCEPT, decimalToMinor, formatPkrMinor, validateTopUpProof, walletBillingApi } from '../api/walletBillingApi';
import type { CommercialReceivingAccount } from '../api/commercialBillingApi';

const METHOD_LABELS: Record<string, string> = { bank_transfer: 'Bank Transfer', easypaisa: 'EasyPaisa', jazzcash: 'JazzCash', raast: 'Raast' };
const STEPS = ['Amount', 'Send payment', 'Confirm'] as const;

function newKey(): string {
  if (typeof crypto !== 'undefined' && typeof crypto.randomUUID === 'function') return crypto.randomUUID();
  return `topup_${Date.now()}_${Math.random().toString(36).slice(2, 11)}`;
}

export function describeTopUpError(error: unknown): string {
  // A plain sentence only: an internal "CODE: sentence" prefix from an older server is dropped.
  const message = (error as { message?: string } | null)?.message?.replace(/^[A-Z][A-Z0-9_]{2,}:\s*/, '');
  return message && message.length < 300 ? message : 'The top-up could not be submitted. Please check the details and try again.';
}

const fileSize = (bytes: number) => (bytes >= 1024 * 1024 ? `${(bytes / 1024 / 1024).toFixed(1)} MB` : `${Math.max(1, Math.round(bytes / 1024))} KB`);

function CopyValue({ label, value }: { label: string; value: string }) {
  const [copied, setCopied] = useState(false);
  const copy = async () => {
    try {
      await navigator.clipboard?.writeText(value);
      setCopied(true);
      window.setTimeout(() => setCopied(false), 1800);
    } catch {
      setCopied(false);
    }
  };
  return (
    <div className="flex items-center justify-between gap-3 py-2">
      <div className="min-w-0">
        <p className="text-[11px] uppercase tracking-wide text-ink-muted">{label}</p>
        <p className="text-sm font-semibold text-ink break-all select-all">{value}</p>
      </div>
      <Button type="button" variant="outline" size="sm" onClick={copy} aria-label={`Copy ${label}`} className="shrink-0">
        {copied ? <Check className="w-3.5 h-3.5 mr-1.5 text-accent-strong" aria-hidden="true" /> : <Copy className="w-3.5 h-3.5 mr-1.5" aria-hidden="true" />}
        {copied ? 'Copied' : 'Copy'}
      </Button>
    </div>
  );
}

/**
 * The guided Add Money flow, as a dialog (a bottom sheet on small screens): 1) amount and method, 2) where to send the money,
 * 3) reference and payment proof, then a pending-verification confirmation. It only COLLECTS a request: the wallet is credited later,
 * and only after OrderPilot verifies the payment. Validation, the proof rules, the receiving-account requirement and the idempotency key
 * (one per distinct claim, reused on a retry) are exactly those of the original form. Only the owner is ever given this dialog.
 */
export function AddMoneyDialog({ open, onOpenChange, minimumMinor, methods, accounts, canTopUp, onSubmitted, onViewStatus, returnFocusTo }: {
  open: boolean;
  onOpenChange: (open: boolean) => void;
  minimumMinor: number;
  methods: string[];
  accounts: CommercialReceivingAccount[];
  canTopUp: boolean;
  onSubmitted: () => Promise<void> | void;
  onViewStatus: () => void;
  /** The control that opened the dialog: focus goes back to it when the dialog closes (there is no Radix trigger to do it). */
  returnFocusTo?: { current: HTMLElement | null };
}) {
  const [step, setStep] = useState<1 | 2 | 3 | 'done'>(1);
  const [amount, setAmount] = useState('');
  const [method, setMethod] = useState('');
  const [reference, setReference] = useState('');
  const [notes, setNotes] = useState('');
  const [showNotes, setShowNotes] = useState(false);
  const [file, setFile] = useState<File | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [dragging, setDragging] = useState(false);
  const fileInput = useRef<HTMLInputElement | null>(null);
  const amountInput = useRef<HTMLInputElement | null>(null);

  // One key per distinct claim: a retry of the same claim reuses it (so the backend can recognise it), an edited claim gets a new one.
  const keyRef = useRef<{ fingerprint: string; key: string } | null>(null);
  const keyFor = (fingerprint: string): string => {
    if (!keyRef.current || keyRef.current.fingerprint !== fingerprint) keyRef.current = { fingerprint, key: newKey() };
    return keyRef.current.key;
  };

  const selectedMethod = methods.includes(method) ? method : (methods[0] ?? '');
  const matchingAccounts = accounts.filter((a) => a.method === selectedMethod);
  const amountMinor = decimalToMinor(amount);

  // A fresh dialog each time it opens; a method that stops being offered is never kept.
  useEffect(() => {
    if (open) {
      setStep(1); setAmount(''); setMethod(''); setReference(''); setNotes(''); setShowNotes(false); setFile(null); setError(null);
      keyRef.current = null;
    }
  }, [open]);

  const submit = useMutation({
    mutationFn: async () => {
      if (amountMinor === null) throw new Error('Enter a valid amount in PKR (up to 2 decimals).');
      if (minimumMinor > 0 && amountMinor < minimumMinor) throw new Error(`The minimum top-up is ${formatPkrMinor(minimumMinor)}.`);
      if (amountMinor > TOPUP_MAX_MINOR) throw new Error(`The largest single top-up is ${formatPkrMinor(TOPUP_MAX_MINOR)}.`);
      if (!canTopUp) throw new Error('Top-ups are not available right now because no payment details could be shown for this method.');
      if (!selectedMethod) throw new Error('Choose a payment method.');
      if (!reference.trim()) throw new Error('Enter the transaction reference.');
      const proofError = validateTopUpProof(file);
      if (proofError) throw new Error(proofError);

      const fingerprint = [amountMinor, selectedMethod, reference.trim(), notes.trim(), file!.name, file!.size].join('|');
      return walletBillingApi.submitTopUp({
        amountMinor, paymentMethod: selectedMethod, reference: reference.trim(), notes: notes.trim() || undefined,
        file: file!, idempotencyKey: keyFor(fingerprint),
      });
    },
    onSuccess: async () => {
      keyRef.current = null;
      setError(null);
      setStep('done');
      await onSubmitted();
    },
    onError: (e) => setError(describeTopUpError(e)),
  });

  const stepNumber = step === 'done' ? 3 : step;
  const checkAmount = (): string | null => {
    if (amountMinor === null) return 'Enter a valid amount in PKR (up to 2 decimals).';
    if (minimumMinor > 0 && amountMinor < minimumMinor) return `The minimum top-up is ${formatPkrMinor(minimumMinor)}.`;
    if (amountMinor > TOPUP_MAX_MINOR) return `The largest single top-up is ${formatPkrMinor(TOPUP_MAX_MINOR)}.`;
    if (!selectedMethod) return 'Choose a payment method.';
    if (matchingAccounts.length === 0) return 'Payment details are not available for this method.';
    return null;
  };
  const next = () => {
    setError(null);
    if (step === 1) {
      const problem = checkAmount();
      if (problem) { setError(problem); return; }
      setStep(2);
    } else if (step === 2) {
      setStep(3);
    }
  };
  const back = () => { setError(null); setStep(step === 3 ? 2 : 1); };
  const onSubmit = (event: React.FormEvent) => {
    event.preventDefault();
    if (submit.isPending) return;           // no duplicate submissions
    if (step !== 3) { next(); return; }
    setError(null);
    submit.mutate();
  };
  const choose = (picked: File | null | undefined) => {
    if (!picked) return;
    setFile(picked);
    setError(null);
  };
  const onDrop = (event: DragEvent<HTMLElement>) => {
    event.preventDefault();
    setDragging(false);
    choose(event.dataTransfer?.files?.[0]);
  };
  // Closing is blocked while a request is in flight so a claim is never half-sent.
  const handleOpenChange = (value: boolean) => { if (!value && submit.isPending) return; onOpenChange(value); };

  const methodLabel = METHOD_LABELS[selectedMethod] ?? selectedMethod;

  return (
    <Dialog open={open} onOpenChange={handleOpenChange}>
      <DialogContent
        className="p-0 gap-0 w-full max-w-lg sm:max-w-xl grid-cols-[minmax(0,1fr)] overflow-x-hidden top-auto bottom-0 translate-y-0 rounded-b-none sm:top-[50%] sm:bottom-auto sm:translate-y-[-50%] sm:rounded-2xl max-h-[92dvh]"
        onOpenAutoFocus={(e) => { e.preventDefault(); window.setTimeout(() => amountInput.current?.focus(), 0); }}
        onCloseAutoFocus={(e) => { e.preventDefault(); returnFocusTo?.current?.focus(); }}
        data-testid="add-money-dialog"
      >
        <form onSubmit={onSubmit} aria-label="Add wallet funds" data-testid="add-money-form" className="flex flex-col min-h-0 min-w-0">
          <DialogHeader className="p-5 sm:p-6 pb-3 text-left">
            <DialogTitle>{step === 'done' ? 'Request sent' : 'Add money to your wallet'}</DialogTitle>
            <DialogDescription>
              {step === 'done' ? 'We will add the money after we verify your payment.' : 'Send a payment, then tell us about it. Your wallet is credited after OrderPilot verifies it.'}
            </DialogDescription>
            {step !== 'done' && (
              <ol className="flex items-center gap-2 pt-3" aria-label={`Step ${stepNumber} of 3`} data-testid="add-money-steps">
                {STEPS.map((label, i) => {
                  const n = i + 1;
                  const state = n < stepNumber ? 'done' : n === stepNumber ? 'current' : 'todo';
                  return (
                    <li key={label} className="flex-1 min-w-0" aria-current={state === 'current' ? 'step' : undefined}>
                      <div className={`h-1.5 rounded-full ${state === 'todo' ? 'bg-line' : 'bg-accent'}`} />
                      <p className={`mt-1 text-[11px] font-medium truncate ${state === 'current' ? 'text-ink' : 'text-ink-muted'}`}>{n}. {label}</p>
                    </li>
                  );
                })}
              </ol>
            )}
          </DialogHeader>

          <div className="px-5 sm:px-6 pb-4 space-y-4 overflow-y-auto min-h-0 min-w-0">
            {step === 1 && (
              <div className="space-y-4" data-testid="add-money-step-1">
                <label className="block text-sm font-medium text-ink space-y-1.5">
                  How much do you want to add?
                  <div className="relative">
                    <span className="absolute left-3 top-1/2 -translate-y-1/2 text-sm font-semibold text-ink-muted" aria-hidden="true">Rs.</span>
                    <Input
                      ref={amountInput} inputMode="decimal" value={amount} onChange={(e) => setAmount(e.target.value)} aria-label="Amount in PKR"
                      placeholder={String(Math.ceil(minimumMinor / 100))} className="pl-11 h-12 text-lg font-semibold"
                    />
                  </div>
                  <span className="block text-xs font-normal text-ink-muted">Minimum top-up {formatPkrMinor(minimumMinor)}.</span>
                </label>
                <div role="radiogroup" aria-label="Payment method" className="space-y-2">
                  <p className="text-sm font-medium text-ink">How will you pay?</p>
                  <div className="grid grid-cols-1 sm:grid-cols-2 gap-2">
                    {methods.map((m) => {
                      const on = m === selectedMethod;
                      return (
                        <button
                          key={m} type="button" role="radio" aria-checked={on} onClick={() => setMethod(m)}
                          className={`min-h-12 rounded-xl border px-3.5 py-2.5 text-left text-sm font-semibold transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-accent/30 ${on ? 'border-accent bg-accent-soft text-accent-strong' : 'border-line bg-paper text-ink hover:bg-counter'}`}
                        >
                          {METHOD_LABELS[m] ?? m}
                        </button>
                      );
                    })}
                  </div>
                </div>
              </div>
            )}

            {step === 2 && (
              <div className="space-y-4" data-testid="add-money-step-2">
                <div className="rounded-xl bg-accent-soft border border-accent/30 p-4">
                  <p className="text-xs text-accent-strong">Send exactly</p>
                  <p className="text-2xl font-bold text-accent-strong tabular-nums" data-testid="send-amount">{amountMinor !== null ? formatPkrMinor(amountMinor) : ''}</p>
                  <p className="text-xs text-accent-strong">by {methodLabel}</p>
                </div>
                <div className="rounded-xl border border-line divide-y divide-line px-4" data-testid="receiving-accounts">
                  {matchingAccounts.map((a) => (
                    <div key={a.id} className="py-1">
                      <p className="pt-2 text-sm font-semibold text-ink">{a.label}{a.provider_name ? ` · ${a.provider_name}` : ''}</p>
                      <CopyValue label="Account title" value={a.account_title} />
                      {a.account_number && <CopyValue label="Account number" value={a.account_number} />}
                      {a.iban && <CopyValue label="IBAN" value={a.iban} />}
                      {a.raast_id && <CopyValue label="Raast ID" value={a.raast_id} />}
                      {a.instructions && <p className="text-xs text-ink-muted pb-2">{a.instructions}</p>}
                    </div>
                  ))}
                </div>
                <p className="text-xs leading-5 text-ink-muted rounded-xl bg-counter border border-line p-3">
                  This is a manual transfer you make from your own bank or wallet app. It is not an automatic card charge. Keep the receipt or a screenshot: you will upload it next.
                </p>
              </div>
            )}

            {step === 3 && (
              <div className="space-y-4" data-testid="add-money-step-3">
                <dl className="grid grid-cols-2 gap-3 rounded-xl bg-counter border border-line p-3 text-sm">
                  <div><dt className="text-[11px] uppercase tracking-wide text-ink-muted">Amount</dt><dd className="font-semibold text-ink" data-testid="summary-amount">{amountMinor !== null ? formatPkrMinor(amountMinor) : ''}</dd></div>
                  <div className="min-w-0"><dt className="text-[11px] uppercase tracking-wide text-ink-muted">Paid to</dt><dd className="font-semibold text-ink truncate" data-testid="summary-account">{methodLabel}{matchingAccounts[0] ? ` · ${matchingAccounts[0].account_title}` : ''}</dd></div>
                </dl>
                <label className="block text-sm font-medium text-ink space-y-1.5">
                  Transaction reference
                  <Input value={reference} onChange={(e) => setReference(e.target.value)} maxLength={160} aria-label="Transaction reference" placeholder="From your payment receipt" className="h-11" />
                </label>
                <div>
                  <p className="text-sm font-medium text-ink mb-1.5">Payment proof</p>
                  <input ref={fileInput} type="file" accept={TOPUP_PROOF_ACCEPT} onChange={(e) => choose(e.target.files?.[0])} aria-label="Payment proof" className="sr-only" tabIndex={-1} />
                  {file ? (
                    <div className="flex items-center gap-3 rounded-xl border border-line p-3" data-testid="proof-file">
                      <span className="rounded-lg bg-accent-soft text-accent p-2" aria-hidden="true"><FileText className="w-4 h-4" /></span>
                      <div className="min-w-0 flex-1">
                        <p className="text-sm font-medium text-ink truncate">{file.name}</p>
                        <p className="text-xs text-ink-muted">{fileSize(file.size)}</p>
                      </div>
                      <Button type="button" variant="outline" size="sm" onClick={() => fileInput.current?.click()}>Replace</Button>
                      <Button type="button" variant="ghost" size="sm" onClick={() => { setFile(null); if (fileInput.current) fileInput.current.value = ''; }} aria-label="Remove payment proof"><X className="w-4 h-4" aria-hidden="true" /></Button>
                    </div>
                  ) : (
                    <button
                      type="button"
                      onClick={() => fileInput.current?.click()}
                      onDragOver={(e) => { e.preventDefault(); setDragging(true); }} onDragLeave={() => setDragging(false)} onDrop={onDrop}
                      className={`w-full rounded-xl border-2 border-dashed px-4 py-6 text-center transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-accent/30 ${dragging ? 'border-accent bg-accent-soft' : 'border-line-strong hover:bg-counter'}`}
                      data-testid="proof-dropzone"
                    >
                      <UploadCloud className="w-6 h-6 mx-auto text-ink-subtle" aria-hidden="true" />
                      <span className="block text-sm font-medium text-ink mt-2">Drop your receipt here, or tap to choose</span>
                      <span className="block text-xs text-ink-muted mt-1">JPG, PNG, WebP or PDF, up to 10 MB</span>
                    </button>
                  )}
                </div>
                {showNotes ? (
                  <label className="block text-sm font-medium text-ink space-y-1.5">
                    Note (optional)
                    <Input value={notes} onChange={(e) => setNotes(e.target.value)} maxLength={500} aria-label="Notes" />
                  </label>
                ) : (
                  <button type="button" className="text-xs font-medium text-accent hover:underline" onClick={() => setShowNotes(true)}>Add a note (optional)</button>
                )}
              </div>
            )}

            {step === 'done' && (
              <div className="py-4 text-center space-y-3" data-testid="add-money-done" role="status" aria-live="polite">
                <span className="mx-auto flex h-12 w-12 items-center justify-center rounded-full bg-accent-soft text-accent"><CheckCircle2 className="w-6 h-6" aria-hidden="true" /></span>
                <p className="text-base font-semibold text-ink">Top-up submitted for verification. Wallet funds will be added only after approval.</p>
                <p className="text-sm text-ink-muted">Your wallet balance has not changed yet. You can follow the request in your activity.</p>
              </div>
            )}

            {error && (
              <div role="alert" className="flex items-start gap-2 text-xs rounded-xl border border-danger/30 bg-danger-soft text-danger p-3">
                <AlertCircle className="w-4 h-4 shrink-0 mt-0.5" aria-hidden="true" /><span>{error}</span>
              </div>
            )}
          </div>

          <div className="flex flex-col-reverse sm:flex-row sm:items-center sm:justify-between gap-2 border-t border-line p-4 sm:px-6">
            {step === 'done' ? (
              <>
                <Button type="button" variant="outline" className="min-h-11" onClick={() => { onOpenChange(false); onViewStatus(); }}>View top-up status</Button>
                <Button type="button" className="min-h-11" onClick={() => onOpenChange(false)}>Done</Button>
              </>
            ) : (
              <>
                {step === 1 ? (
                  <Button type="button" variant="outline" className="min-h-11" onClick={() => onOpenChange(false)} disabled={submit.isPending}>Cancel</Button>
                ) : (
                  <Button type="button" variant="outline" className="min-h-11" onClick={back} disabled={submit.isPending}><ArrowLeft className="w-4 h-4 mr-1.5" aria-hidden="true" /> Back</Button>
                )}
                {step === 3 ? (
                  <Button type="submit" className="min-h-11" disabled={submit.isPending || !canTopUp}>
                    {submit.isPending && <Loader2 className="w-4 h-4 mr-1.5 animate-spin" aria-hidden="true" />}
                    Submit request
                  </Button>
                ) : (
                  <Button type="submit" className="min-h-11">{step === 2 ? "I've sent the payment" : 'Continue'}</Button>
                )}
              </>
            )}
          </div>
        </form>
      </DialogContent>
    </Dialog>
  );
}
