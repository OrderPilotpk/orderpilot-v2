import { useState } from 'react';
import { Download, Loader2, Printer } from 'lucide-react';
import { Button } from '../../../components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from '../../../components/ui/dialog';
import { formatInZone } from '../../../lib/billingDisplay';
import { formatPkrMinor } from '../../settings/api/walletBillingApi';
import { INVOICE_STATUS, KIND_LABELS, PAYMENT_VIEW, StatusBadge, dayInZone } from './billingViews';
import { printBlob, saveBlob, subscriptionBillingApi, type SubscriptionInvoice, type SubscriptionPayment } from './subscriptionBillingApi';

const METHOD_LABELS: Record<string, string> = { bank_transfer: 'Bank transfer', easypaisa: 'EasyPaisa', jazzcash: 'JazzCash', raast: 'Raast' };

function Fact({ label, children, testId }: { label: string; children: React.ReactNode; testId?: string }) {
  return (
    <div className="min-w-0">
      <dt className="text-xs text-ink-muted">{label}</dt>
      <dd className="break-words text-sm font-semibold text-ink" data-testid={testId}>{children}</dd>
    </div>
  );
}

/**
 * One invoice (and, once the payment is verified, its separate payment receipt) as a branded document. Every value is what Laravel
 * returned for this restaurant; the PDF buttons fetch the same server-rendered documents, and Print prints that PDF.
 */
export function InvoiceDetailDialog({ invoice, payment, restaurantName, timezone, view, onViewChange, onClose }: {
  invoice: SubscriptionInvoice | null;
  payment: SubscriptionPayment | undefined;
  restaurantName: string;
  timezone: string;
  view: 'invoice' | 'receipt';
  onViewChange: (view: 'invoice' | 'receipt') => void;
  onClose: () => void;
}) {
  const [busy, setBusy] = useState<string | null>(null);
  const [error, setError] = useState<string | null>(null);
  const hasReceipt = Boolean(invoice?.has_receipt && invoice.payment);

  const run = async (key: string, load: () => Promise<Blob>, then: (blob: Blob) => void) => {
    setBusy(key); setError(null);
    try { then(await load()); } catch { setError('The document could not be loaded. Please try again.'); } finally { setBusy(null); }
  };

  return (
    <Dialog open={invoice !== null} onOpenChange={(next) => { if (!next) { setError(null); onClose(); } }}>
      <DialogContent className="max-w-xl" data-testid="invoice-detail-dialog">
        {invoice && (() => {
          const period = payment?.activated_period;
          const isReceipt = view === 'receipt' && hasReceipt;
          const fileBase = isReceipt ? `receipt-${invoice.invoice_number}` : `invoice-${invoice.invoice_number}`;
          const load = isReceipt ? () => subscriptionBillingApi.downloadReceipt(invoice.payment!.id) : () => subscriptionBillingApi.downloadInvoicePdf(invoice.id);
          const planLabel = `${invoice.plan_name ?? 'Your plan'}${invoice.plan_version ? `, version ${invoice.plan_version}` : ''}`;
          return (
            <>
              <DialogHeader className="space-y-1 border-b border-line pb-4 pr-10">
                <p className="text-sm font-bold tracking-tight text-accent">OrderPilot</p>
                <DialogTitle data-testid="invoice-detail-title">{isReceipt ? 'Payment receipt' : 'Invoice'} {invoice.invoice_number}</DialogTitle>
                <DialogDescription>{isReceipt ? `Payment received from ${restaurantName}.` : `Billed to ${restaurantName}.`}</DialogDescription>
              </DialogHeader>

              {hasReceipt && (
                <div role="group" aria-label="Document" className="inline-flex w-fit rounded-lg border border-line p-0.5">
                  {(['invoice', 'receipt'] as const).map((v) => (
                    <button
                      key={v} type="button" aria-pressed={view === v} onClick={() => onViewChange(v)} data-testid={`invoice-detail-tab-${v}`}
                      className={`min-h-9 rounded-md px-3 text-sm font-medium focus:outline-none focus-visible:ring-2 focus-visible:ring-accent ${view === v ? 'bg-accent text-white' : 'text-ink-muted hover:text-ink'}`}
                    >{v === 'invoice' ? 'Invoice' : 'Receipt'}</button>
                  ))}
                </div>
              )}

              {isReceipt ? (
                <dl className="grid grid-cols-1 gap-x-4 gap-y-3 sm:grid-cols-2" data-testid="receipt-detail">
                  <Fact label="Receipt for invoice">{invoice.invoice_number}</Fact>
                  <Fact label="Status">{payment ? <StatusBadge view={PAYMENT_VIEW[payment.status]} /> : <StatusBadge view={PAYMENT_VIEW.verified} />}</Fact>
                  <Fact label="Amount paid" testId="receipt-amount"><span className="tabular-nums">{formatPkrMinor(payment?.amount_minor ?? invoice.amount_minor)}</span></Fact>
                  <Fact label="Verified on">{formatInZone(payment?.verified_at ?? invoice.paid_at, timezone)}</Fact>
                  <Fact label="Payment method">{payment?.payment_method ? (METHOD_LABELS[payment.payment_method] ?? payment.payment_method) : ''}</Fact>
                  <Fact label="Reference" testId="receipt-reference">{payment?.external_reference ?? ''}</Fact>
                  <Fact label="Plan">{planLabel}</Fact>
                  <Fact label="Period covered">{period ? `${dayInZone(period.starts_at, timezone)} to ${dayInZone(period.ends_at, timezone)}` : ''}</Fact>
                </dl>
              ) : (
                <dl className="grid grid-cols-1 gap-x-4 gap-y-3 sm:grid-cols-2" data-testid="invoice-detail">
                  <Fact label="Invoice number">{invoice.invoice_number}<span className="block text-xs font-normal text-ink-muted">{KIND_LABELS[invoice.kind] ?? invoice.kind}</span></Fact>
                  <Fact label="Status"><StatusBadge view={INVOICE_STATUS[invoice.status]} testId="invoice-detail-status" /></Fact>
                  <Fact label="Plan">{planLabel}</Fact>
                  <Fact label="Amount" testId="invoice-detail-amount"><span className="tabular-nums">{formatPkrMinor(invoice.amount_minor)}</span></Fact>
                  <Fact label="Issued">{dayInZone(invoice.issued_at, timezone)}</Fact>
                  <Fact label={invoice.status === 'paid' ? 'Paid on' : 'Due'}>{dayInZone(invoice.status === 'paid' ? invoice.paid_at : invoice.due_at, timezone)}</Fact>
                  <Fact label="Period">{period ? `${dayInZone(period.starts_at, timezone)} to ${dayInZone(period.ends_at, timezone)}` : invoice.expected_period_start ? `Starts ${dayInZone(invoice.expected_period_start, timezone)}` : ''}</Fact>
                  <Fact label="Payment" testId="invoice-detail-payment">
                    {payment ? (
                      <>
                        <StatusBadge view={PAYMENT_VIEW[payment.status]} />
                        {payment.external_reference && <span className="mt-1 block text-xs font-normal text-ink-muted">Reference {payment.external_reference}</span>}
                      </>
                    ) : 'No payment submitted'}
                  </Fact>
                  {invoice.status === 'void' && invoice.void_reason && <Fact label="Void reason">{invoice.void_reason}</Fact>}
                </dl>
              )}

              {error && <p role="alert" className="text-sm text-danger" data-testid="invoice-detail-error">{error}</p>}
              <div className="flex flex-wrap gap-2 border-t border-line pt-4">
                <Button type="button" className="min-h-11" disabled={busy !== null} data-testid="invoice-detail-download" onClick={() => void run('dl', load, (b) => saveBlob(b, `${fileBase}.pdf`))}>
                  {busy === 'dl' ? <Loader2 className="mr-1.5 h-4 w-4 animate-spin" aria-hidden="true" /> : <Download className="mr-1.5 h-4 w-4" aria-hidden="true" />}Download PDF
                </Button>
                <Button type="button" variant="outline" className="min-h-11" disabled={busy !== null} data-testid="invoice-detail-print" onClick={() => void run('print', load, printBlob)}>
                  {busy === 'print' ? <Loader2 className="mr-1.5 h-4 w-4 animate-spin" aria-hidden="true" /> : <Printer className="mr-1.5 h-4 w-4" aria-hidden="true" />}Print
                </Button>
              </div>
            </>
          );
        })()}
      </DialogContent>
    </Dialog>
  );
}
