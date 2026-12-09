import { useEffect, useRef, useState, type ReactNode } from 'react';
import { AlertTriangle, Loader2 } from 'lucide-react';
import { Button } from '../../../../components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '../../../../components/ui/dialog';
import { useQueryClient } from '@tanstack/react-query';
import { servicingStore, useServicingDisabled } from './servicingStore';
import { STATUS_KEY } from './subscriptionApi';
import { mapSubscriptionError, money, rupeesToMinor, type SubscriptionErrorInfo } from './subscriptionLogic';

export const SERVICING_OFF_HINT = 'Monthly servicing is switched off on this server, so changes are disabled.';

/** Shown on every screen that changes subscription money state when the server reports servicing off (status read) or has refused a change with SUBSCRIPTION_SERVICING_DISABLED. */
export function ServicingBanner() {
  const disabled = useServicingDisabled();
  const client = useQueryClient();
  if (!disabled) return null;
  return (
    <div role="status" aria-live="polite" className="flex flex-wrap items-start gap-3 rounded-xl border border-warning/30 bg-warning-soft p-3 text-sm text-warning" data-testid="servicing-disabled-banner">
      <AlertTriangle className="mt-0.5 h-4 w-4 shrink-0" aria-hidden="true" />
      <div className="min-w-0 flex-1">
        <p className="font-semibold">Monthly servicing is switched off</p>
        <p>The server reports that monthly servicing is off (SUBSCRIPTION_SERVICING_DISABLED). You can still read payments, invoices and exceptions, but verifying, rejecting, reversing, resolving, voiding and granting are disabled until servicing is switched on.</p>
      </div>
      <Button size="sm" variant="outline" onClick={() => { servicingStore.reset(); void client.invalidateQueries({ queryKey: STATUS_KEY }); }} data-testid="servicing-recheck">Check again</Button>
    </div>
  );
}

/** Inline error block for a refused action. role=alert so a screen reader announces it. */
export function ActionError({ error, testId = 'action-error' }: { error: SubscriptionErrorInfo | null; testId?: string }) {
  if (!error) return null;
  return (
    <div role="alert" className="rounded-lg border border-danger/30 bg-danger-soft p-3 text-sm text-danger" data-testid={testId} data-code={error.code ?? ''}>
      <p className="font-semibold">{error.sameActor ? 'A different administrator is required' : error.servicingDisabled ? 'Monthly servicing is switched off' : 'The change was not made'}</p>
      <p>{error.message}</p>
    </div>
  );
}

/** Polite live region for success messages (verified, rejected, ...). */
export function LiveStatus({ message, testId = 'live-status' }: { message: string | null; testId?: string }) {
  return <p role="status" aria-live="polite" className={message ? 'rounded-lg border border-success/30 bg-success-soft p-3 text-sm text-success' : 'sr-only'} data-testid={testId}>{message ?? ''}</p>;
}

interface VerifyProps {
  open: boolean;
  business: string;
  invoiceNumber: string | null;
  invoiceAmountMinor: number;
  reference: string;
  submittedBy: string | null;
  pending: boolean;
  error: SubscriptionErrorInfo | null;
  onCancel: () => void;
  onConfirm: (amountMinor: number) => void;
  onCloseAutoFocus?: (event: Event) => void;
}

/** Verify: the administrator types what the bank statement shows. It has to equal the invoice; the server enforces it (and that the verifier is not the submitter). */
export function VerifyDialog({ open, business, invoiceNumber, invoiceAmountMinor, reference, submittedBy, pending, error, onCancel, onConfirm, onCloseAutoFocus }: VerifyProps) {
  const [text, setText] = useState('');
  const [confirmed, setConfirmed] = useState(false);
  const locked = useRef(false);
  const disabledByServicing = useServicingDisabled();
  useEffect(() => { if (open) { setText(''); setConfirmed(false); locked.current = false; } }, [open]);
  useEffect(() => { if (!pending) locked.current = false; }, [pending]);
  const minor = rupeesToMinor(text);
  const invalid = text.trim() !== '' && minor === null;
  const differs = minor !== null && minor !== invoiceAmountMinor;
  const canSubmit = minor !== null && confirmed && !pending && !disabledByServicing;
  const submit = () => { if (!canSubmit || locked.current || minor === null) return; locked.current = true; onConfirm(minor); };
  return (
    <Dialog open={open} onOpenChange={(next) => { if (!next && !pending) onCancel(); }}>
      <DialogContent className="max-h-[90vh] overflow-y-auto sm:max-w-lg" data-testid="verify-dialog" onCloseAutoFocus={onCloseAutoFocus}>
        <DialogHeader>
          <DialogTitle>Verify payment</DialogTitle>
          <DialogDescription>{business} · Invoice {invoiceNumber ?? '—'} · Reference {reference}</DialogDescription>
        </DialogHeader>
        <p className="rounded-lg border border-warning/30 bg-warning-soft p-3 text-xs text-warning">
          The proof is evidence only. Check the money in OrderPilot&apos;s receiving account. Verifying starts the restaurant&apos;s paid period and cannot be repeated.
          {submittedBy ? ` ${submittedBy} submitted this payment, so a different administrator must verify it.` : ' The administrator who submitted a payment cannot verify it.'}
        </p>
        <label className="block text-sm font-medium text-ink" htmlFor="verify-amount">
          Amount received in the bank (Rs.)
          <input
            id="verify-amount" value={text} onChange={(e) => setText(e.target.value)} inputMode="decimal" autoComplete="off" required aria-required="true"
            aria-invalid={invalid || differs} aria-describedby="verify-amount-help" data-testid="verify-amount"
            className="mt-1 w-full rounded-lg border border-line-strong bg-paper px-3 py-2 text-base text-ink focus-visible:border-accent focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-accent/25 sm:text-sm"
          />
        </label>
        <p id="verify-amount-help" className="text-xs text-ink-muted" aria-live="polite" data-testid="verify-amount-help">
          {invalid ? 'Enter a number with at most two decimals.' : differs ? `This differs from the invoice (${money(invoiceAmountMinor)}). It will be refused: a payment is verified only when the received amount equals the invoice exactly.` : `The invoice is ${money(invoiceAmountMinor)}. Type the amount the bank shows.`}
        </p>
        <label className="flex items-start gap-2 text-sm">
          <input type="checkbox" className="mt-1" checked={confirmed} onChange={(e) => setConfirmed(e.target.checked)} data-testid="verify-confirm-funds" />
          <span>I confirmed this money is in the receiving account and matches reference {reference}.</span>
        </label>
        {disabledByServicing && <p role="alert" className="rounded-lg border border-warning/30 bg-warning-soft p-3 text-sm text-warning" data-testid="dialog-blocked">{SERVICING_OFF_HINT}</p>}
        <ActionError error={error} testId="dialog-error" />
        <DialogFooter className="gap-2">
          <Button type="button" variant="outline" onClick={onCancel} disabled={pending}>Cancel</Button>
          <Button type="button" onClick={submit} disabled={!canSubmit} data-testid="verify-confirm">
            {pending && <Loader2 className="mr-2 h-4 w-4 animate-spin" aria-hidden="true" />}Verify payment
          </Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  );
}

/** Dialog with a short plain-language explanation of what happens (reverse, void, refund confirm...). Children go above the form. */
export function Explain({ children, tone = 'warning' }: { children: ReactNode; tone?: 'warning' | 'neutral' }) {
  return <div className={`rounded-lg border p-3 text-sm ${tone === 'warning' ? 'border-warning/30 bg-warning-soft text-warning' : 'border-line bg-counter text-ink'}`}>{children}</div>;
}

export { mapSubscriptionError };
