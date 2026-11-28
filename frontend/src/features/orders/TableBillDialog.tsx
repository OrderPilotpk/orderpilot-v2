import { useState } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { AlertTriangle } from 'lucide-react';
import { Button } from '../../components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '../../components/ui/dialog';
import { tableBillsApi } from '../../api/tableRequests.api';
import { toast } from 'sonner';

const money = (value: number) => `Rs. ${Math.round(value).toLocaleString('en-PK')}`;

const ORDER_STAGE_WORDS: Record<string, string> = {
  ORDER_STILL_NEW: 'new and not confirmed yet',
  ORDER_STILL_PENDING: 'waiting to be confirmed',
  ORDER_STILL_CONFIRMED: 'confirmed but not started in the kitchen',
  ORDER_STILL_PREPARING: 'still preparing',
};

/** Plain-words reason a table cannot be closed yet. Shared by the bill dialog and the Open tables list. */
export function blockerCopy(blocker: { code: string; orderNumber?: string }) {
  const order = blocker.orderNumber || 'An order';
  const stage = ORDER_STAGE_WORDS[blocker.code];
  if (stage) return `${order} is ${stage}.`;
  switch (blocker.code) {
    case 'ACTIVE_ORDER_CHANGE_REQUEST':
      return `${blocker.orderNumber ? `${order} has` : 'An order has'} a customer change or cancel request that is still open. Resolve it first.`;
    case 'UNSUPPORTED_PAYMENT_METHOD':
      return `${order} was not placed as pay-at-table, so it cannot be collected here. Settle it on its own.`;
    case 'UNSUPPORTED_PAYMENT_STATUS':
      return `${order} has a payment that needs attention (for example a rejected or unverified payment). Resolve it first.`;
    case 'UNSUPPORTED_ORDER_STATUS':
      return `${order} is in a stage that cannot be closed from here. Open the order to review it.`;
    default:
      return `${order} has an issue that must be resolved first.`;
  }
}

const paymentWords = (status: string) => {
  switch (status) {
    case 'paid': return 'Paid';
    case 'pending': return 'Not paid yet';
    case 'verification_pending': return 'Payment being verified';
    case 'awaiting_receipt': return 'Waiting for receipt';
    case 'rejected': return 'Payment rejected';
    case 'failed': return 'Payment failed';
    default: return status.replace(/_/g, ' ');
  }
};
const statusWords = (status: string) => status.charAt(0).toUpperCase() + status.slice(1).replace(/_/g, ' ');

export function TableBillDialog({ sessionId, open, onClose }: { sessionId: string | null; open: boolean; onClose: () => void }) {
  const queryClient = useQueryClient();
  const [confirming, setConfirming] = useState(false);
  const bill = useQuery({ queryKey: ['table-bill', sessionId], queryFn: () => tableBillsApi.get(sessionId!), enabled: open && !!sessionId });
  // A visit whose only orders were cancelled has nothing to collect: it is only closed, so the wording must not talk about payment.
  const nothingToCollect = bill.data?.tableTotal === 0;
  const settle = useMutation({
    mutationFn: () => tableBillsApi.settleAndClose(sessionId!),
    onSuccess: (result) => {
      queryClient.invalidateQueries({ queryKey: ['orders'] });
      queryClient.invalidateQueries({ queryKey: ['table-service-requests'] });
      queryClient.invalidateQueries({ queryKey: ['order-change-requests'] });
      queryClient.invalidateQueries({ queryKey: ['kitchen-orders'] });
      queryClient.invalidateQueries({ queryKey: ['table-bill', sessionId] });
      queryClient.invalidateQueries({ queryKey: ['open-table-sessions'] });
      toast.success(nothingToCollect
        ? `Table ${result.tableNumber} closed.`
        : `Table ${result.tableNumber} payment collected and visit closed.`);
      setConfirming(false);
      onClose();
    },
    onError: (error: { message?: string }) => toast.error(error.message || 'Unable to collect table payment.'),
  });
  const data = bill.data;
  const closeLabel = nothingToCollect ? 'Close table' : 'Collect Payment & Close Table';

  return <Dialog open={open} onOpenChange={(value) => !value && onClose()}>
    <DialogContent className="max-w-lg">
      <DialogHeader><DialogTitle>Table {data?.tableNumber || '—'} — Current Bill</DialogTitle><DialogDescription>Collect the whole table at the end of the visit, with or without a bill request from the guest.</DialogDescription></DialogHeader>
      {bill.isLoading && <p className="py-8 text-sm text-ink-muted">Loading table bill…</p>}
      {data && <div className="space-y-4">
        <div className="max-h-60 space-y-2 overflow-y-auto">{data.orders.map((order) => <div key={order.id} className="flex justify-between rounded-lg bg-counter p-3 text-sm"><span>{order.orderNumber} <span className="text-ink-muted">({statusWords(order.status)} · {paymentWords(order.paymentStatus)})</span></span><strong>{money(order.total)}</strong></div>)}</div>
        <dl className="space-y-1 border-t pt-3 text-sm"><div className="flex justify-between"><dt>Table Total</dt><dd>{money(data.tableTotal)}</dd></div><div className="flex justify-between"><dt>Already Paid</dt><dd>{money(data.amountPaid)}</dd></div><div className="flex justify-between text-base font-bold"><dt>Amount Due</dt><dd>{money(data.amountDue)}</dd></div></dl>
        {data.blockers.length > 0 && <div className="rounded-xl border border-warning/30 bg-warning-soft p-3 text-sm text-amber-950"><div className="mb-1 flex items-center gap-1 font-bold"><AlertTriangle className="h-4 w-4" />Settlement blocked</div>{data.blockers.map((blocker, index) => <p key={index}>{blockerCopy(blocker)}</p>)}</div>}
        {confirming && <div className="rounded-xl border border-line bg-counter p-3 text-sm">{nothingToCollect
          ? <strong>Nothing to collect. Close Table {data.tableNumber}?</strong>
          : <><strong>Collect {money(data.amountDue)} and close Table {data.tableNumber}?</strong><p className="mt-1 text-ink-muted">Unpaid orders will be marked paid and served orders completed. The table is then free for the next guest.</p></>}</div>}
      </div>}
      <DialogFooter>{confirming ? <><Button variant="outline" onClick={() => setConfirming(false)} disabled={settle.isPending}>Cancel</Button><Button onClick={() => settle.mutate()} disabled={settle.isPending}>{settle.isPending ? (nothingToCollect ? 'Closing…' : 'Collecting…') : closeLabel}</Button></> : <><Button variant="outline" onClick={onClose}>Close</Button><Button onClick={() => setConfirming(true)} disabled={!data?.canSettleAndClose}>{closeLabel}</Button></>}</DialogFooter>
    </DialogContent>
  </Dialog>;
}
