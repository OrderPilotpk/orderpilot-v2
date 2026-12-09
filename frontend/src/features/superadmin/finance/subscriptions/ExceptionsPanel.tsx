import { useEffect, useState } from 'react';
import { useQuery } from '@tanstack/react-query';
import { Loader2 } from 'lucide-react';
import { Link } from 'react-router-dom';
import { Badge } from '../../../../components/ui/badge';
import { Button } from '../../../../components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '../../../../components/ui/dialog';
import { Skeleton } from '../../../../components/ui/skeleton';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '../../../../components/ui/table';
import { TopUpRestaurantPicker } from '../TopUpRestaurantPicker';
import { useRestoreFocus } from '../plans/useRestoreFocus';
import { subscriptionApi, useExceptions, useRefunds, useSubscriptionMutations } from './subscriptionApi';
import { exceptionAwaiting, formatDateTime, KIND_LABEL, MANUAL_KINDS, mapSubscriptionError, METHODS, METHOD_LABEL, money, RESOLUTION_LABEL, rupeesToMinor, type SubscriptionErrorInfo } from './subscriptionLogic';
import { useServicingDisabled } from './servicingStore';
import { ActionError, Explain, LiveStatus, SERVICING_OFF_HINT } from './SubscriptionUi';
import type { ManualExceptionKind, PaymentException } from './subscriptionTypes';

const fieldCls = 'mt-1 w-full rounded-lg border border-line-strong bg-paper px-3 py-2 text-base text-ink focus-visible:border-accent focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-accent/25 sm:text-sm';

type Dlg = { kind: 'open' } | { kind: 'resolve'; exception: PaymentException } | { kind: 'confirm'; exception: PaymentException } | null;

function useDialogState() {
  const [error, setError] = useState<SubscriptionErrorInfo | null>(null);
  return { error, setError };
}

function OpenExceptionDialog({ open, onClose, onDone, onCloseAutoFocus }: { open: boolean; onClose: () => void; onDone: (m: string) => void; onCloseAutoFocus: (e: Event) => void }) {
  const { openException } = useSubscriptionMutations();
  const { error, setError } = useDialogState();
  const servicingOff = useServicingDisabled();
  const [businessId, setBusinessId] = useState<string | undefined>();
  const [kind, setKind] = useState<ManualExceptionKind>('unmatched_receipt');
  const [amount, setAmount] = useState('');
  const [reason, setReason] = useState('');
  const [method, setMethod] = useState('');
  const [reference, setReference] = useState('');
  useEffect(() => { if (open) { setBusinessId(undefined); setKind('unmatched_receipt'); setAmount(''); setReason(''); setMethod(''); setReference(''); setError(null); } }, [open, setError]);
  const minor = rupeesToMinor(amount);
  const refOk = (!method && !reference.trim()) || (!!method && reference.trim().length > 0);
  const can = !!businessId && minor !== null && minor > 0 && reason.trim().length >= 3 && refOk && !openException.isPending && !servicingOff;
  const submit = async () => {
    if (!can || !businessId || minor === null) return;
    setError(null);
    try {
      await openException.mutateAsync({ business_id: businessId, kind, amount_minor: minor, reason: reason.trim(), ...(method ? { payment_method: method, reference: reference.trim() } : {}) });
      onDone('Exception opened.');
      onClose();
    } catch (e) { setError(mapSubscriptionError(e)); }
  };
  return (
    <Dialog open={open} onOpenChange={(next) => { if (!next && !openException.isPending) onClose(); }}>
      <DialogContent className="max-h-[90vh] overflow-y-auto sm:max-w-lg" data-testid="open-exception-dialog" onCloseAutoFocus={onCloseAutoFocus}>
        <DialogHeader>
          <DialogTitle>Open payment exception</DialogTitle>
          <DialogDescription>Record money that does not fit an invoice. An exception never creates coverage and never moves money.</DialogDescription>
        </DialogHeader>
        <div className="space-y-3">
          <div><span className="block text-sm font-medium text-ink" id="exc-biz-label">Restaurant</span><div className="mt-1" aria-labelledby="exc-biz-label"><TopUpRestaurantPicker selectedId={businessId} onPick={setBusinessId} /></div></div>
          <label className="block text-sm font-medium text-ink">Kind
            <select className={fieldCls} value={kind} onChange={(e) => setKind(e.target.value as ManualExceptionKind)} data-testid="exc-kind">
              {MANUAL_KINDS.map((k) => <option key={k} value={k}>{KIND_LABEL[k]}</option>)}
            </select>
          </label>
          <label className="block text-sm font-medium text-ink">Amount (Rs.)
            <input className={fieldCls} value={amount} onChange={(e) => setAmount(e.target.value)} inputMode="decimal" data-testid="exc-amount" aria-invalid={amount.trim() !== '' && minor === null} />
          </label>
          <div className="grid grid-cols-2 gap-2">
            <label className="block text-sm font-medium text-ink">Method (optional)
              <select className={fieldCls} value={method} onChange={(e) => setMethod(e.target.value)} data-testid="exc-method"><option value="">None</option>{METHODS.map((m) => <option key={m} value={m}>{METHOD_LABEL[m]}</option>)}</select>
            </label>
            <label className="block text-sm font-medium text-ink">Bank reference
              <input className={fieldCls} value={reference} onChange={(e) => setReference(e.target.value)} disabled={!method} data-testid="exc-reference" />
            </label>
          </div>
          <label className="block text-sm font-medium text-ink">Reason (required, recorded in the audit trail)
            <textarea className={fieldCls} rows={3} value={reason} onChange={(e) => setReason(e.target.value)} maxLength={500} required aria-required="true" data-testid="exc-reason" />
          </label>
        </div>
        {servicingOff && <p role="alert" className="rounded-lg border border-warning/30 bg-warning-soft p-3 text-sm text-warning" data-testid="dialog-blocked">{SERVICING_OFF_HINT}</p>}
        <ActionError error={error} testId="dialog-error" />
        <DialogFooter className="gap-2">
          <Button variant="outline" onClick={onClose} disabled={openException.isPending}>Cancel</Button>
          <Button onClick={() => void submit()} disabled={!can} data-testid="exc-open-confirm">{openException.isPending && <Loader2 className="mr-2 h-4 w-4 animate-spin" aria-hidden="true" />}Open exception</Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  );
}

type Resolution = 'link' | 'refund' | 'dismiss';

function ResolveDialog({ exception, onClose, onDone, onCloseAutoFocus }: { exception: PaymentException | null; onClose: () => void; onDone: (m: string) => void; onCloseAutoFocus: (e: Event) => void }) {
  const { resolveException } = useSubscriptionMutations();
  const { error, setError } = useDialogState();
  const servicingOff = useServicingDisabled();
  const [resolution, setResolution] = useState<Resolution>('dismiss');
  const [invoiceId, setInvoiceId] = useState('');
  const [method, setMethod] = useState<string>('bank_transfer');
  const [reference, setReference] = useState('');
  const [reason, setReason] = useState('');
  useEffect(() => { if (exception) { setResolution(exception.kind === 'duplicate_transfer' ? 'refund' : 'dismiss'); setInvoiceId(exception.related_invoice_id ?? ''); setMethod('bank_transfer'); setReference(''); setReason(''); setError(null); } }, [exception, setError]);
  const open = useQuery({
    queryKey: ['sub-open-invoices', exception?.business_id], enabled: !!exception && resolution === 'link',
    queryFn: () => subscriptionApi.invoices({ business_id: exception!.business_id, status: 'open', per_page: 20 }),
  });
  const can = !!exception && !resolveException.isPending && !servicingOff && (
    resolution === 'dismiss' ? reason.trim().length >= 3
      : resolution === 'refund' ? reference.trim().length > 0
        : true);
  const submit = async () => {
    if (!exception || !can) return;
    setError(null);
    try {
      await resolveException.mutateAsync({
        id: exception.id, resolution,
        ...(resolution === 'link' && invoiceId ? { invoice_id: invoiceId } : {}),
        ...(resolution === 'refund' ? { payment_method: method, reference: reference.trim() } : {}),
        ...(reason.trim() ? { reason: reason.trim() } : {}),
      });
      onDone(resolution === 'refund' ? 'Refund step 1 recorded. A different administrator must confirm it.' : resolution === 'link' ? 'Exception linked to the invoice.' : 'Exception dismissed.');
      onClose();
    } catch (e) { setError(mapSubscriptionError(e)); }
  };
  const dup = exception?.kind === 'duplicate_transfer';
  return (
    <Dialog open={!!exception} onOpenChange={(next) => { if (!next && !resolveException.isPending) onClose(); }}>
      <DialogContent className="max-h-[90vh] overflow-y-auto sm:max-w-lg" data-testid="resolve-dialog" onCloseAutoFocus={onCloseAutoFocus}>
        <DialogHeader>
          <DialogTitle>Resolve exception</DialogTitle>
          <DialogDescription>{exception ? `${KIND_LABEL[exception.kind]} · ${money(exception.amount_minor)}` : ''}</DialogDescription>
        </DialogHeader>
        <fieldset className="space-y-1.5">
          <legend className="text-sm font-medium text-ink">Resolution</legend>
          {([['link', 'Link to an open invoice'], ['refund', 'Refund outside OrderPilot'], ['dismiss', 'Dismiss with a reason']] as const).map(([value, label]) => (
            <label key={value} className="flex items-center gap-2 text-sm">
              <input type="radio" name="resolution" value={value} checked={resolution === value} disabled={value === 'link' && dup} onChange={() => setResolution(value)} data-testid={`resolution-${value}`} />
              {label}{value === 'link' && dup ? ' (not allowed for a duplicate transfer)' : ''}
            </label>
          ))}
        </fieldset>
        {resolution === 'link' && (
          <div className="space-y-2">
            <Explain tone="neutral">Linking only releases this transfer reference for the one submission that pays the invoice. The normal submit and verify path then runs; the amount must equal the invoice.</Explain>
            <label className="block text-sm font-medium text-ink">Open invoice
              <select className={fieldCls} value={invoiceId} onChange={(e) => setInvoiceId(e.target.value)} data-testid="link-invoice">
                <option value="">{exception?.related_invoice_id ? 'The invoice recorded on the exception' : 'Choose an invoice'}</option>
                {(open.data?.data ?? []).map((i) => <option key={i.id} value={i.id}>{i.invoice_number} · {money(i.amount_minor)}</option>)}
              </select>
            </label>
          </div>
        )}
        {resolution === 'refund' && (
          <div className="space-y-2">
            <Explain>Refunds take two different administrators. This step records the refund method and bank reference and keeps the exception open. A second administrator then confirms it, which writes the refund record. The refund reference must differ from the received money&apos;s reference. Nothing is sent from here.</Explain>
            <div className="grid grid-cols-2 gap-2">
              <label className="block text-sm font-medium text-ink">Refund method
                <select className={fieldCls} value={method} onChange={(e) => setMethod(e.target.value)} data-testid="refund-method">{METHODS.map((m) => <option key={m} value={m}>{METHOD_LABEL[m]}</option>)}</select>
              </label>
              <label className="block text-sm font-medium text-ink">Refund bank reference
                <input className={fieldCls} value={reference} onChange={(e) => setReference(e.target.value)} data-testid="refund-reference" required aria-required="true" />
              </label>
            </div>
          </div>
        )}
        <label className="block text-sm font-medium text-ink">{resolution === 'dismiss' ? 'Reason (required, recorded in the audit trail)' : 'Reason (optional)'}
          <textarea className={fieldCls} rows={3} value={reason} onChange={(e) => setReason(e.target.value)} maxLength={500} required={resolution === 'dismiss'} aria-required={resolution === 'dismiss'} data-testid="resolve-reason" />
        </label>
        {servicingOff && <p role="alert" className="rounded-lg border border-warning/30 bg-warning-soft p-3 text-sm text-warning" data-testid="dialog-blocked">{SERVICING_OFF_HINT}</p>}
        <ActionError error={error} testId="dialog-error" />
        <DialogFooter className="gap-2">
          <Button variant="outline" onClick={onClose} disabled={resolveException.isPending}>Cancel</Button>
          <Button onClick={() => void submit()} disabled={!can} data-testid="resolve-confirm">{resolveException.isPending && <Loader2 className="mr-2 h-4 w-4 animate-spin" aria-hidden="true" />}{resolution === 'refund' ? 'Record refund (step 1)' : resolution === 'link' ? 'Link exception' : 'Dismiss exception'}</Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  );
}

function ConfirmRefundDialog({ exception, onClose, onDone, onCloseAutoFocus }: { exception: PaymentException | null; onClose: () => void; onDone: (m: string) => void; onCloseAutoFocus: (e: Event) => void }) {
  const { confirmRefund } = useSubscriptionMutations();
  const { error, setError } = useDialogState();
  const servicingOff = useServicingDisabled();
  useEffect(() => { if (exception) setError(null); }, [exception, setError]);
  const submit = async () => {
    if (!exception) return;
    setError(null);
    try { await confirmRefund.mutateAsync(exception.id); onDone('Refund confirmed and recorded. The exception is closed.'); onClose(); } catch (e) { setError(mapSubscriptionError(e)); }
  };
  return (
    <Dialog open={!!exception} onOpenChange={(next) => { if (!next && !confirmRefund.isPending) onClose(); }}>
      <DialogContent className="sm:max-w-lg" data-testid="confirm-refund-dialog" onCloseAutoFocus={onCloseAutoFocus}>
        <DialogHeader>
          <DialogTitle>Confirm refund (step 2)</DialogTitle>
          <DialogDescription>{exception ? `${KIND_LABEL[exception.kind]} · ${money(exception.amount_minor)}` : ''}</DialogDescription>
        </DialogHeader>
        {exception && (
          <dl className="grid grid-cols-2 gap-2 text-sm">
            <div><dt className="text-xs text-ink-muted">Refund method</dt><dd className="font-semibold" data-testid="confirm-method">{METHOD_LABEL[exception.refund_method ?? ''] ?? exception.refund_method ?? '—'}</dd></div>
            <div><dt className="text-xs text-ink-muted">Refund bank reference</dt><dd className="font-semibold" data-testid="confirm-reference">{exception.refund_reference ?? '—'}</dd></div>
          </dl>
        )}
        <Explain>Check that this refund really left the bank account. Confirming writes the append-only refund record and closes the exception. You must be a different administrator from the one who requested it; there is no override.</Explain>
        {servicingOff && <p role="alert" className="rounded-lg border border-warning/30 bg-warning-soft p-3 text-sm text-warning" data-testid="dialog-blocked">{SERVICING_OFF_HINT}</p>}
        <ActionError error={error} testId="dialog-error" />
        <DialogFooter className="gap-2">
          <Button variant="outline" onClick={onClose} disabled={confirmRefund.isPending}>Cancel</Button>
          <Button onClick={() => void submit()} disabled={confirmRefund.isPending || servicingOff} data-testid="confirm-refund-submit">{confirmRefund.isPending && <Loader2 className="mr-2 h-4 w-4 animate-spin" aria-hidden="true" />}Confirm refund</Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  );
}

const shortId = (id: string) => id.slice(0, 8);

/** Reconciliation: list, open, resolve (link / refund / dismiss), confirm a refund as the second administrator, and the append-only refund records. */
export function ExceptionsPanel() {
  const [status, setStatus] = useState<'open' | 'resolved'>('open');
  const list = useExceptions(status);
  const refunds = useRefunds();
  const servicingOff = useServicingDisabled();
  const [dialog, setDialog] = useState<Dlg>(null);
  const [done, setDone] = useState<string | null>(null);
  const focus = useRestoreFocus('[data-testid="exceptions-panel"]');
  const start = (d: Exclude<Dlg, null>) => { focus.remember(); setDone(null); setDialog(d); };
  const rows = list.data?.data ?? [];

  return (
    <div className="space-y-4" data-testid="exceptions-panel">
      <div className="flex flex-wrap items-center justify-between gap-2">
        <div role="group" aria-label="Exception status" className="inline-flex rounded-lg border border-line p-0.5">
          {(['open', 'resolved'] as const).map((s) => (
            <button key={s} type="button" aria-pressed={status === s} onClick={() => setStatus(s)} data-testid={`exc-tab-${s}`}
              className={`min-h-9 rounded-md px-3 text-sm font-medium ${status === s ? 'bg-slate-900 text-white' : 'text-ink hover:bg-counter'}`}>{s === 'open' ? 'Open' : 'Resolved'}</button>
          ))}
        </div>
        <Button onClick={() => start({ kind: 'open' })} disabled={servicingOff} title={servicingOff ? SERVICING_OFF_HINT : undefined} data-testid="open-exception">Open exception…</Button>
      </div>
      <LiveStatus message={done} testId="exceptions-live" />
      {list.isLoading ? <div role="status" aria-label="Loading exceptions" className="space-y-2"><Skeleton className="h-12 w-full" /><Skeleton className="h-12 w-full" /></div>
        : list.isError ? <p role="alert" className="text-sm text-danger" data-testid="exceptions-error">{mapSubscriptionError(list.error).message}</p>
          : rows.length === 0 ? <p className="rounded-xl border border-dashed border-line p-6 text-center text-sm text-ink-muted" data-testid="exceptions-empty">{status === 'open' ? 'No open payment exceptions.' : 'No resolved exceptions yet.'}</p> : (
            <div className="overflow-x-auto rounded-xl border border-line">
              <Table data-testid="exceptions-table">
                <TableHeader><TableRow><TableHead>Restaurant</TableHead><TableHead>Kind</TableHead><TableHead>Amount</TableHead><TableHead>Reference</TableHead><TableHead>State</TableHead><TableHead>Opened</TableHead><TableHead><span className="sr-only">Actions</span></TableHead></TableRow></TableHeader>
                <TableBody>
                  {rows.map((e) => (
                    <TableRow key={e.id} data-testid="exception-row" data-exception-id={e.id}>
                      <TableCell><Link className="text-accent-strong underline" to={`/admin/businesses/${e.business_id}`} title={e.business_id}>{shortId(e.business_id)}</Link></TableCell>
                      <TableCell>{KIND_LABEL[e.kind] ?? e.kind}{e.kind === 'payment_not_activatable' && <Badge variant="warning" className="ml-2" data-testid="system-exception-badge">Automatic</Badge>}</TableCell>
                      <TableCell>{money(e.amount_minor)}</TableCell>
                      <TableCell className="max-w-40 truncate" title={e.reference_key ?? undefined}>{e.reference_key ?? '—'}</TableCell>
                      <TableCell>
                        {exceptionAwaiting(e) ? <Badge variant="warning" data-testid="awaiting-badge">Awaiting second administrator</Badge>
                          : e.status === 'open' ? <Badge variant="warning">Open</Badge>
                            : <Badge variant="neutral">{RESOLUTION_LABEL[e.resolution ?? ''] ?? 'Resolved'}</Badge>}
                        {e.reason && <p className="mt-1 max-w-56 truncate text-xs text-ink-muted" title={e.reason}>{e.reason}</p>}
                      </TableCell>
                      <TableCell>{formatDateTime(e.created_at)}</TableCell>
                      <TableCell>
                        {e.status === 'open' && !e.awaiting_second_administrator && <Button size="sm" variant="outline" disabled={servicingOff} title={servicingOff ? SERVICING_OFF_HINT : undefined} onClick={() => start({ kind: 'resolve', exception: e })} data-testid="resolve-exception" aria-label={`Resolve ${KIND_LABEL[e.kind]} exception of ${money(e.amount_minor)}`}>Resolve…</Button>}
                        {exceptionAwaiting(e) && <Button size="sm" disabled={servicingOff} title={servicingOff ? SERVICING_OFF_HINT : undefined} onClick={() => start({ kind: 'confirm', exception: e })} data-testid="confirm-refund" aria-label={`Confirm refund of ${money(e.amount_minor)}`}>Confirm refund…</Button>}
                      </TableCell>
                    </TableRow>
                  ))}
                </TableBody>
              </Table>
            </div>
          )}

      <section aria-labelledby="refunds-h" data-testid="refunds-section">
        <h3 id="refunds-h" className="text-sm font-semibold text-ink">Refund records</h3>
        <p className="text-xs text-ink-muted">Append-only. A refund never changes a payment or coverage.</p>
        {refunds.isLoading ? <Skeleton className="mt-2 h-10 w-full" /> : (refunds.data?.data ?? []).length === 0 ? <p className="mt-2 text-sm text-ink-muted" data-testid="refunds-empty">No refunds recorded.</p> : (
          <ul className="mt-2 divide-y divide-line rounded-xl border border-line text-sm" data-testid="refund-list">
            {(refunds.data?.data ?? []).map((r) => <li key={r.id} className="flex flex-wrap justify-between gap-2 p-3"><span>{money(r.amount_minor)} · {r.bank_reference ?? '—'}</span><span className="text-ink-muted">{formatDateTime(r.created_at)}</span></li>)}
          </ul>
        )}
      </section>

      <OpenExceptionDialog open={dialog?.kind === 'open'} onClose={() => setDialog(null)} onDone={setDone} onCloseAutoFocus={focus.onCloseAutoFocus} />
      <ResolveDialog exception={dialog?.kind === 'resolve' ? dialog.exception : null} onClose={() => setDialog(null)} onDone={setDone} onCloseAutoFocus={focus.onCloseAutoFocus} />
      <ConfirmRefundDialog exception={dialog?.kind === 'confirm' ? dialog.exception : null} onClose={() => setDialog(null)} onDone={setDone} onCloseAutoFocus={focus.onCloseAutoFocus} />
    </div>
  );
}
