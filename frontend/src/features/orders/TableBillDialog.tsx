import { useState } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { AlertTriangle } from 'lucide-react';
import { Button } from '../../components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '../../components/ui/dialog';
import { tableBillsApi } from '../../api/tableRequests.api';
import { toast } from 'sonner';

const money = (value: number) => `Rs. ${Math.round(value).toLocaleString('en-PK')}`;

function blockerCopy(blocker: { code: string; orderNumber?: string }) {
  const order = blocker.orderNumber || 'An order';
  if (blocker.code === 'READY_ORDER_NOT_HANDED_OFF') return `${order} is Ready but has not been served yet.`;
  if (blocker.code === 'ACTIVE_ORDER_CHANGE_REQUEST') return 'A customer change request is still pending.';
  if (blocker.code.startsWith('ORDER_STILL_')) return `${order} is still ${blocker.code.replace('ORDER_STILL_', '').toLowerCase().replace(/_/g, ' ')}.`;
  return `${order} has a payment or lifecycle issue that must be resolved first.`;
}

export function TableBillDialog({ sessionId, open, onClose }: { sessionId: string | null; open: boolean; onClose: () => void }) {
  const queryClient = useQueryClient();
  const [confirming, setConfirming] = useState(false);
  const bill = useQuery({ queryKey: ['table-bill', sessionId], queryFn: () => tableBillsApi.get(sessionId!), enabled: open && !!sessionId });
  const settle = useMutation({
    mutationFn: () => tableBillsApi.settleAndClose(sessionId!),
    onSuccess: (result) => {
      queryClient.invalidateQueries({ queryKey: ['orders'] });
      queryClient.invalidateQueries({ queryKey: ['table-service-requests'] });
      queryClient.invalidateQueries({ queryKey: ['order-change-requests'] });
      queryClient.invalidateQueries({ queryKey: ['kitchen-orders'] });
      queryClient.invalidateQueries({ queryKey: ['table-bill', sessionId] });
      toast.success(`Table ${result.tableNumber} payment collected and visit closed.`);
      setConfirming(false);
      onClose();
    },
    onError: (error: { message?: string }) => toast.error(error.message || 'Unable to collect table payment.'),
  });
  const data = bill.data;

  return <Dialog open={open} onOpenChange={(value) => !value && onClose()}>
    <DialogContent className="max-w-lg">
      <DialogHeader><DialogTitle>Table {data?.tableNumber || '—'} — Current Bill</DialogTitle><DialogDescription>Pay at Table settlement for this table visit.</DialogDescription></DialogHeader>
      {bill.isLoading && <p className="py-8 text-sm text-slate-500">Loading table bill…</p>}
      {data && <div className="space-y-4">
        <div className="max-h-60 space-y-2 overflow-y-auto">{data.orders.map((order) => <div key={order.id} className="flex justify-between rounded-lg bg-slate-50 p-3 text-sm"><span>{order.orderNumber} <span className="text-slate-500">({order.status})</span></span><strong>{money(order.total)}</strong></div>)}</div>
        <dl className="space-y-1 border-t pt-3 text-sm"><div className="flex justify-between"><dt>Table Total</dt><dd>{money(data.tableTotal)}</dd></div><div className="flex justify-between"><dt>Already Paid</dt><dd>{money(data.amountPaid)}</dd></div><div className="flex justify-between text-base font-bold"><dt>Amount Due</dt><dd>{money(data.amountDue)}</dd></div></dl>
        {data.blockers.length > 0 && <div className="rounded-xl border border-amber-300 bg-amber-50 p-3 text-sm text-amber-950"><div className="mb-1 flex items-center gap-1 font-bold"><AlertTriangle className="h-4 w-4" />Settlement blocked</div>{data.blockers.map((blocker, index) => <p key={index}>{blockerCopy(blocker)}</p>)}</div>}
        {confirming && <div className="rounded-xl border border-slate-200 bg-slate-50 p-3 text-sm"><strong>Collect {money(data.amountDue)} and close Table {data.tableNumber}?</strong><p className="mt-1 text-slate-600">Remaining Pay-at-Table orders will be marked paid, served Ready orders completed, and new orders require a new Table QR visit.</p></div>}
      </div>}
      <DialogFooter>{confirming ? <><Button variant="outline" onClick={() => setConfirming(false)} disabled={settle.isPending}>Cancel</Button><Button onClick={() => settle.mutate()} disabled={settle.isPending}>{settle.isPending ? 'Collecting…' : 'Collect Payment & Close Table'}</Button></> : <><Button variant="outline" onClick={onClose}>Close</Button><Button onClick={() => setConfirming(true)} disabled={!data?.canSettleAndClose}>Collect Payment & Close Table</Button></>}</DialogFooter>
    </DialogContent>
  </Dialog>;
}
