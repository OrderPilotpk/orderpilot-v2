import React from 'react';
import { Badge } from '../../../components/ui/badge';
import { Button } from '../../../components/ui/button';
import {
  Dialog,
  DialogContent,
  DialogDescription,
  DialogFooter,
  DialogHeader,
  DialogTitle,
} from '../../../components/ui/dialog';
import type { Statement } from '../api/commercialBillingAdminApi';

interface WeeklyBillDetailDialogProps {
  statement: Statement;
  onClose: () => void;
}

export function WeeklyBillDetailDialog({
  statement,
  onClose,
}: WeeklyBillDetailDialogProps) {
  const getBillStatusBadge = (status: string) => {
    switch (status) {
      case 'finalized':
        return (
          <Badge variant="outline" className="border-emerald-300 bg-emerald-50 text-emerald-700 text-[10px]">
            Finalized
          </Badge>
        );
      case 'open':
        return (
          <Badge variant="outline" className="border-blue-300 bg-blue-50 text-blue-700 text-[10px]">
            Open
          </Badge>
        );
      default:
        return (
          <Badge variant="outline" className="border-slate-200 bg-slate-100 text-slate-600 text-[10px]">
            {status}
          </Badge>
        );
    }
  };

  const getPaymentStatusBadge = (status: string) => {
    switch (status) {
      case 'paid':
        return (
          <Badge variant="outline" className="border-emerald-300 bg-emerald-50 text-emerald-700 text-[10px]">
            Paid
          </Badge>
        );
      case 'partial':
        return (
          <Badge variant="outline" className="border-amber-300 bg-amber-50 text-amber-700 text-[10px]">
            Partial
          </Badge>
        );
      case 'unpaid':
        return (
          <Badge variant="outline" className="border-rose-300 bg-rose-50 text-rose-700 text-[10px]">
            Unpaid
          </Badge>
        );
      default:
        return (
          <Badge variant="outline" className="border-slate-200 bg-slate-100 text-slate-600 text-[10px]">
            {status}
          </Badge>
        );
    }
  };

  const formatDateTime = (val: string | null | undefined) => {
    if (!val) return '—';
    try {
      const d = new Date(val);
      if (isNaN(d.getTime())) return val;
      return d.toLocaleString();
    } catch {
      return val;
    }
  };

  const formatDate = (val: string | null | undefined) => {
    if (!val) return '—';
    try {
      const d = new Date(val);
      if (isNaN(d.getTime())) return val;
      return d.toLocaleDateString();
    } catch {
      return val;
    }
  };

  return (
    <Dialog open onOpenChange={(open) => !open && onClose()}>
      <DialogContent className="max-w-xl max-h-[85vh] overflow-y-auto" data-testid="weekly-bill-detail-dialog">
        <DialogHeader>
          <div className="flex items-center justify-between">
            <div className="flex items-center gap-2">
              <Badge variant="outline" className="border-slate-200 bg-slate-50 text-[10px]">
                Weekly Bill
              </Badge>
              <span className="font-mono text-xs text-slate-500">{statement.statement_number}</span>
            </div>
            {statement.business?.name && (
              <span className="text-xs font-semibold text-slate-700">{statement.business.name}</span>
            )}
          </div>
          <DialogTitle className="text-lg font-bold text-slate-900">Weekly Bill Details</DialogTitle>
          <DialogDescription className="text-xs text-slate-500">
            Period: {formatDate(statement.period?.start)} to {formatDate(statement.period?.end)}
          </DialogDescription>
        </DialogHeader>

        <div className="space-y-4 py-2 text-xs">
          {/* Status Bar */}
          <div className="flex flex-wrap items-center gap-4 rounded-lg bg-slate-50 p-3 border border-slate-200">
            <div>
              <span className="text-[10px] font-semibold text-slate-400 block uppercase">Bill Status</span>
              {getBillStatusBadge(statement.statement_status)}
            </div>
            <div>
              <span className="text-[10px] font-semibold text-slate-400 block uppercase">Payment Status</span>
              {getPaymentStatusBadge(statement.collection_status)}
            </div>
            <div>
              <span className="text-[10px] font-semibold text-slate-400 block uppercase">Finalized</span>
              <span className="font-medium text-slate-800">
                {statement.finalized_at ? formatDateTime(statement.finalized_at) : 'Open (Not Finalized)'}
              </span>
            </div>
            <div>
              <span className="text-[10px] font-semibold text-slate-400 block uppercase">Due Date</span>
              <span className="font-medium text-slate-800">
                {statement.due_at ? formatDate(statement.due_at) : 'None'}
              </span>
            </div>
          </div>

          {/* Key Totals */}
          <div className="grid grid-cols-2 sm:grid-cols-4 gap-2.5">
            <div className="rounded-lg bg-slate-50 p-2.5 border border-slate-200">
              <span className="text-[10px] text-slate-500 font-semibold uppercase block">Amount Due</span>
              <div className="text-sm font-bold text-slate-900 mt-0.5">{statement.final_payable.formatted}</div>
            </div>
            <div className="rounded-lg bg-slate-50 p-2.5 border border-slate-200">
              <span className="text-[10px] text-slate-500 font-semibold uppercase block">Received</span>
              <div className="text-sm font-bold text-slate-900 mt-0.5">{statement.settled.formatted}</div>
            </div>
            <div className="rounded-lg bg-slate-50 p-2.5 border border-slate-200">
              <span className="text-[10px] text-slate-500 font-semibold uppercase block">Remaining</span>
              <div className={`text-sm font-bold mt-0.5 ${statement.outstanding.minor > 0 ? 'text-amber-700' : 'text-slate-900'}`}>
                {statement.outstanding.formatted}
              </div>
            </div>
            <div className="rounded-lg bg-slate-50 p-2.5 border border-slate-200">
              <span className="text-[10px] text-slate-500 font-semibold uppercase block">Adjustments</span>
              <div className="text-sm font-bold text-slate-900 mt-0.5">{statement.adjustments.formatted}</div>
            </div>
          </div>

          {/* Financial Breakdown */}
          <div className="space-y-1.5 border-t border-slate-100 pt-3 text-xs">
            <div className="flex justify-between py-1 border-b border-slate-50">
              <span className="text-slate-500">Billable Orders:</span>
              <span className="font-semibold text-slate-900">{statement.billable_orders}</span>
            </div>
            <div className="flex justify-between py-1 border-b border-slate-50">
              <span className="text-slate-500">Billable Sales:</span>
              <span className="font-semibold text-slate-900">{statement.eligible_order_value.formatted}</span>
            </div>
            <div className="flex justify-between py-1 border-b border-slate-50">
              <span className="text-slate-500">OrderPilot Fee:</span>
              <span className="font-semibold text-slate-900">{statement.gross_fee.formatted}</span>
            </div>
          </div>

          {/* Included Orders (Exact membership restore) */}
          {statement.included_orders && statement.included_orders.length > 0 && (
            <div className="rounded-xl border border-slate-200 p-3.5 space-y-2">
              <div className="flex items-center justify-between">
                <h5 className="font-bold text-slate-900 text-xs">
                  Included Orders ({statement.included_orders.length})
                </h5>
                <span className="text-[11px] text-slate-500">Exact Bill Membership</span>
              </div>
              <div className="max-h-44 overflow-y-auto divide-y divide-slate-100 text-xs pr-1">
                {statement.included_orders.map((order) => (
                  <div key={order.id} className="py-2 flex items-center justify-between">
                    <div>
                      <span className="font-semibold text-slate-900">{order.order_number}</span>
                      <span className="text-[11px] text-slate-400 ml-2 capitalize">{order.source_label || order.source}</span>
                    </div>
                    <span className="font-semibold text-slate-700">{order.fee.formatted}</span>
                  </div>
                ))}
              </div>
            </div>
          )}

          {/* Adjustments History */}
          {statement.adjustment_history && statement.adjustment_history.length > 0 && (
            <div className="rounded-xl border border-slate-200 p-3.5 space-y-2">
              <h5 className="font-bold text-slate-900 text-xs">
                Corrections &amp; Adjustments ({statement.adjustment_history.length})
              </h5>
              <div className="max-h-36 overflow-y-auto divide-y divide-slate-100 text-xs pr-1">
                {statement.adjustment_history.map((adj) => (
                  <div key={adj.id} className="py-2 flex items-center justify-between">
                    <div>
                      <span className="font-semibold text-slate-900 capitalize">{adj.type}</span>
                      <span className="text-[11px] text-slate-400 ml-2">{adj.reason}</span>
                    </div>
                    <span className="font-semibold text-slate-700">{adj.amount.formatted}</span>
                  </div>
                ))}
              </div>
            </div>
          )}

          {/* Payment Allocations Received */}
          <div className="space-y-2 border-t border-slate-100 pt-3">
            <h5 className="font-semibold text-slate-900">Settled Payments Received</h5>
            {statement.collections && statement.collections.filter((c) => c.status !== 'reversed').length > 0 ? (
              <div className="space-y-1.5">
                {statement.collections
                  .filter((c) => c.status !== 'reversed')
                  .map((c) => (
                    <div key={c.id} className="flex justify-between rounded bg-emerald-50/60 p-2 border border-emerald-100 text-emerald-900">
                      <span>{c.reference || 'Settlement allocation'}</span>
                      <span className="font-semibold">{c.amount.formatted}</span>
                    </div>
                  ))}
              </div>
            ) : (
              <p className="text-slate-500">No verified payment allocations recorded for this bill.</p>
            )}
          </div>

          {/* Reversed Allocations Section (Distinct Audit Only) */}
          {statement.collections && statement.collections.some((c) => c.status === 'reversed') && (
            <div className="space-y-2 border-t border-slate-100 pt-3">
              <h5 className="font-semibold text-slate-600">Reversed Allocation History (Audit Record)</h5>
              <div className="space-y-1.5">
                {statement.collections
                  .filter((c) => c.status === 'reversed')
                  .map((c) => (
                    <div key={c.id} className="flex justify-between rounded bg-slate-50 p-2 border border-slate-200 text-slate-600">
                      <div>
                        <span>{c.reference || 'Reversed payment allocation'}</span>
                        <span className="ml-2 text-[10px] text-rose-600">(Reversed)</span>
                      </div>
                      <span className="line-through">{c.amount.formatted}</span>
                    </div>
                  ))}
              </div>
              <p className="text-[11px] text-slate-500">
                Reversed allocations do not reduce remaining balance. They are retained strictly for audit tracking.
              </p>
            </div>
          )}
        </div>

        <DialogFooter>
          <Button variant="outline" size="sm" onClick={onClose}>
            Close
          </Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  );
}
