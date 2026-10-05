import { useState } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { BellRing, ReceiptText, FileText, XCircle, ExternalLink, X } from 'lucide-react';
import {
  tableRequestsApi,
  orderChangeRequestsApi,
  type TableServiceRequest,
  type OrderChangeRequest,
} from '../../api/tableRequests.api';
import { Button } from '../../components/ui/button';
import { useUIStore } from '../../store/ui.store';
import { TableBillDialog } from './TableBillDialog';

const tableServiceLabel = (request: TableServiceRequest) =>
  request.type === 'call_waiter'
    ? request.status === 'acknowledged'
      ? 'Staff is on the way'
      : 'Waiter requested'
    : request.status === 'acknowledged'
      ? 'Bill request acknowledged'
      : 'Bill requested';

const formatReason = (value?: string | null) => (value ? value.replace(/_/g, ' ') : null);

const formatCancelReason = (code?: string | null) => {
  if (!code) return 'Other';
  switch (code) {
    case 'ordered_by_mistake':
      return 'Ordered by mistake';
    case 'no_longer_needed':
      return 'No longer needed';
    case 'duplicate_order':
      return 'Duplicate order';
    case 'other':
      return 'Other';
    default:
      return code.replace(/_/g, ' ');
  }
};

const formatOrderStatus = (status?: string | null) =>
  status ? status.charAt(0).toUpperCase() + status.slice(1) : 'New';

const formatTimeAgo = (dateString?: string | null) => {
  if (!dateString) return 'Just now';
  const diffSec = Math.floor((Date.now() - new Date(dateString).getTime()) / 1000);
  if (diffSec < 45) return `${Math.max(1, diffSec)} sec ago`;
  const diffMin = Math.floor(diffSec / 60);
  if (diffMin < 60) return `${diffMin} min ago`;
  return new Date(dateString).toLocaleTimeString([], { hour: 'numeric', minute: '2-digit' });
};

export function TableRequestsPanel() {
  const queryClient = useQueryClient();
  const { openOrderDetail } = useUIStore();

  const [rejectModalRequest, setRejectModalRequest] = useState<OrderChangeRequest | null>(null);
  const [rejectReason, setRejectReason] = useState('');
  const [rejectError, setRejectError] = useState<string | null>(null);
  const [billSessionId, setBillSessionId] = useState<string | null>(null);

  const tableRequestsQuery = useQuery({
    queryKey: ['table-service-requests'],
    queryFn: tableRequestsApi.list,
    refetchInterval: 5000,
  });

  const orderRequestsQuery = useQuery({
    queryKey: ['order-change-requests'],
    queryFn: orderChangeRequestsApi.list,
    refetchInterval: 5000,
  });

  const invalidate = () => {
    queryClient.invalidateQueries({ queryKey: ['table-service-requests'] });
    queryClient.invalidateQueries({ queryKey: ['order-change-requests'] });
  };

  const ackTable = useMutation({ mutationFn: (id: string) => tableRequestsApi.acknowledge(id), onSuccess: invalidate });
  const resTable = useMutation({ mutationFn: (id: string) => tableRequestsApi.resolve(id), onSuccess: invalidate });

  const ackOrder = useMutation({ mutationFn: (id: string) => orderChangeRequestsApi.acknowledge(id), onSuccess: invalidate });
  const resOrder = useMutation({ mutationFn: (id: string) => orderChangeRequestsApi.resolve(id), onSuccess: invalidate });
  const rejectOrder = useMutation({
    mutationFn: ({ id, reason }: { id: string; reason: string }) =>
      orderChangeRequestsApi.reject(id, reason),
    onSuccess: () => {
      setRejectModalRequest(null);
      setRejectReason('');
      setRejectError(null);
      invalidate();
    },
    onError: (err: unknown) => {
      const msg = (err as { message?: string }).message || 'Failed to reject request.';
      setRejectError(msg);
    },
  });

  const tableRequests = tableRequestsQuery.data ?? [];
  const orderRequests = orderRequestsQuery.data ?? [];
  const totalCount = tableRequests.length + orderRequests.length;

  if (totalCount === 0) return null;

  const handleOpenRejectModal = (request: OrderChangeRequest) => {
    setRejectModalRequest(request);
    setRejectReason('');
    setRejectError(null);
  };

  const handleConfirmReject = (e: React.FormEvent) => {
    e.preventDefault();
    if (!rejectModalRequest) return;
    const trimmed = rejectReason.trim();
    if (!trimmed || trimmed.length < 3) {
      setRejectError('Please provide a rejection reason (minimum 3 characters).');
      return;
    }
    if (trimmed.length > 300) {
      setRejectError('Rejection reason cannot exceed 300 characters.');
      return;
    }
    rejectOrder.mutate({ id: rejectModalRequest.id, reason: trimmed });
  };

  return (
    <section className="rounded-2xl border border-amber-200 bg-amber-50/50 p-4 sm:p-5">
      <div className="mb-3 flex items-center gap-2">
        <BellRing className="h-5 w-5 text-amber-700" />
        <h2 className="font-bold text-slate-900">Table & Order Requests</h2>
        <span className="rounded-full bg-amber-100 px-2 py-0.5 text-xs font-bold text-amber-800">
          {totalCount}
        </span>
      </div>

      <div className="grid gap-3 lg:grid-cols-2">
        {/* Table Service Requests */}
        {tableRequests.map((request) => (
          <article
            key={request.id}
            className="rounded-xl border border-amber-200 bg-white p-3.5 shadow-sm"
          >
            <div className="flex items-start justify-between gap-3">
              <div>
                <p className="text-xs font-bold tracking-wide text-slate-500">
                  TABLE {request.tableNumber}
                </p>
                <p className="mt-1 font-semibold text-slate-900">{tableServiceLabel(request)}</p>
                {formatReason(request.reason) && (
                  <p className="mt-1 text-sm text-slate-600">{formatReason(request.reason)}</p>
                )}
                <p className="mt-1 text-xs text-slate-500">{formatTimeAgo(request.requestedAt)}</p>
              </div>
              {request.type === 'request_bill' ? (
                <ReceiptText className="h-5 w-5 text-amber-700 shrink-0" />
              ) : (
                <BellRing className="h-5 w-5 text-amber-700 shrink-0" />
              )}
            </div>
            <div className="mt-3 flex gap-2">
              {request.type === 'request_bill' && (
                <Button size="sm" variant="outline" disabled={!request.tableSessionId} onClick={() => setBillSessionId(request.tableSessionId ?? null)}>
                  Review Bill
                </Button>
              )}
              {request.status === 'requested' && (
                <Button
                  size="sm"
                  disabled={ackTable.isPending}
                  onClick={() => ackTable.mutate(request.id)}
                >
                  Acknowledge
                </Button>
              )}
              <Button
                size="sm"
                variant="outline"
                disabled={resTable.isPending}
                onClick={() => resTable.mutate(request.id)}
              >
                Resolve
              </Button>
            </div>
          </article>
        ))}

        {/* Order Change / Cancel Requests */}
        {orderRequests.map((request) => (
          <article
            key={request.id}
            className="rounded-xl border border-amber-200 bg-white p-3.5 shadow-sm flex flex-col justify-between"
          >
            <div>
              <div className="flex items-start justify-between gap-3">
                <div>
                  <p className="text-xs font-bold tracking-wide text-slate-500">
                    TABLE {request.tableNumber || '—'} • {request.orderNumber || 'OP-ORDER'}
                  </p>
                  <p className="mt-1 font-semibold text-slate-900">
                    {request.type === 'change_order' ? 'Customer change request' : 'Cancellation requested'}
                  </p>
                  {request.type === 'change_order' ? (
                    request.customerNote && (
                      <p className="mt-1 text-sm italic text-slate-700 bg-slate-50 rounded-lg p-2 border border-slate-100">
                        &ldquo;{request.customerNote}&rdquo;
                      </p>
                    )
                  ) : (
                    <div className="mt-1 text-sm text-slate-700">
                      <span className="font-medium text-slate-800">
                        {formatCancelReason(request.reasonCode)}
                      </span>
                      {request.customerNote && (
                        <p className="mt-1 text-xs italic text-slate-600">
                          &ldquo;{request.customerNote}&rdquo;
                        </p>
                      )}
                    </div>
                  )}
                  <div className="mt-2 flex flex-wrap items-center gap-x-3 gap-y-1 text-xs text-slate-500">
                    <span>
                      Order status:{' '}
                      <strong className="font-semibold text-slate-700 capitalize">
                        {formatOrderStatus(request.orderStatus)}
                      </strong>
                    </span>
                    <span>•</span>
                    <span>{formatTimeAgo(request.requestedAt)}</span>
                  </div>
                </div>
                {request.type === 'change_order' ? (
                  <FileText className="h-5 w-5 text-amber-700 shrink-0" />
                ) : (
                  <XCircle className="h-5 w-5 text-rose-600 shrink-0" />
                )}
              </div>
            </div>

            <div className="mt-3.5 flex flex-wrap items-center gap-2 border-t border-slate-100 pt-2.5">
              {request.status === 'requested' && (
                <Button
                  size="sm"
                  disabled={ackOrder.isPending}
                  onClick={() => ackOrder.mutate(request.id)}
                >
                  Acknowledge
                </Button>
              )}
              {request.status === 'acknowledged' && (
                <>
                  <Button
                    size="sm"
                    variant="outline"
                    className="border-rose-300 text-rose-700 hover:bg-rose-50"
                    disabled={rejectOrder.isPending}
                    onClick={() => handleOpenRejectModal(request)}
                  >
                    Reject
                  </Button>
                  <Button
                    size="sm"
                    variant="outline"
                    disabled={resOrder.isPending}
                    onClick={() => resOrder.mutate(request.id)}
                  >
                    Resolve
                  </Button>
                </>
              )}
              <Button
                size="sm"
                variant="ghost"
                className="text-slate-700 hover:text-slate-900 gap-1 ml-auto"
                onClick={() => openOrderDetail(request.orderId)}
              >
                <ExternalLink className="h-3.5 w-3.5" />
                Open Order
              </Button>
            </div>
          </article>
        ))}
      </div>

      <TableBillDialog sessionId={billSessionId} open={Boolean(billSessionId)} onClose={() => setBillSessionId(null)} />

      {/* Reject Reason Modal */}
      {rejectModalRequest && (
        <div className="fixed inset-0 z-50 flex items-center justify-center bg-black/40 p-4">
          <div className="w-full max-w-md rounded-2xl bg-white p-5 shadow-xl space-y-4">
            <div className="flex items-start justify-between">
              <div>
                <h3 className="text-lg font-bold text-slate-900">Reject customer request</h3>
                <p className="text-xs text-slate-500 mt-0.5">
                  TABLE {rejectModalRequest.tableNumber || '—'} • {rejectModalRequest.orderNumber || 'Order'}
                </p>
              </div>
              <button
                type="button"
                className="rounded-lg p-1 text-slate-400 hover:bg-slate-100 hover:text-slate-600"
                onClick={() => setRejectModalRequest(null)}
              >
                <X className="h-5 w-5" />
              </button>
            </div>

            <form onSubmit={handleConfirmReject} className="space-y-3">
              <div>
                <label
                  htmlFor="reject-reason-textarea"
                  className="block text-xs font-bold uppercase tracking-wider text-slate-600 mb-1"
                >
                  Reason for rejection <span className="text-rose-500">*</span>
                </label>
                <textarea
                  id="reject-reason-textarea"
                  value={rejectReason}
                  onChange={(e) => setRejectReason(e.target.value)}
                  placeholder="e.g. Order is already being prepared."
                  rows={3}
                  maxLength={300}
                  className="w-full rounded-xl border border-slate-300 p-3 text-xs focus:outline-none focus:ring-2 focus:ring-amber-500 resize-none"
                  autoFocus
                />
                <p className="mt-1 text-[11px] text-slate-500">
                  This reason will be visible to the customer at the table.
                </p>
              </div>

              {rejectError && (
                <div className="rounded-lg bg-rose-50 p-2.5 text-xs font-semibold text-rose-700 border border-rose-200">
                  {rejectError}
                </div>
              )}

              <div className="flex justify-end gap-2 pt-2 border-t border-slate-100">
                <Button
                  type="button"
                  variant="ghost"
                  size="sm"
                  onClick={() => setRejectModalRequest(null)}
                >
                  Cancel
                </Button>
                <Button
                  type="submit"
                  size="sm"
                  variant="destructive"
                  disabled={rejectOrder.isPending}
                >
                  {rejectOrder.isPending ? 'Rejecting...' : 'Reject Request'}
                </Button>
              </div>
            </form>
          </div>
        </div>
      )}
    </section>
  );
}
