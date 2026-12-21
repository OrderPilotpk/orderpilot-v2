import { useState } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import {
  tableRequestsApi,
  orderChangeRequestsApi,
  type TableServiceRequest,
  type OrderChangeRequest,
} from '../../api/tableRequests.api';
import { Button } from '../../components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from '../../components/ui/dialog';
import { useUIStore } from '../../store/ui.store';
import { useWorkspaceStore } from '../../store/workspace.store';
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

/** The one place a request's who-and-when line is written, so every row reads the same. */
function RequestMeta({ table, order, at }: { table?: string | null; order?: string | null; at?: string | null }) {
  return (
    <p className="text-sm text-ink-muted">
      <span className="font-semibold tabular-nums text-ink">Table {table || '—'}</span>
      {order && <span className="tabular-nums"> · {order}</span>}
      <span> · {formatTimeAgo(at)}</span>
    </p>
  );
}

/** The panel's two lists, per restaurant. The Orders page reads the same queries to wait for their first answer before drawing the board. */
export const tableRequestsQuery = (businessId: string | undefined) => ({ queryKey: ['table-service-requests', businessId], queryFn: tableRequestsApi.list });
export const orderChangeRequestsQuery = (businessId: string | undefined) => ({ queryKey: ['order-change-requests', businessId], queryFn: orderChangeRequestsApi.list });

/**
 * What diners at a table are asking for right now: a waiter, the bill, a change to an order or a cancellation. A ruled list, one row
 * per request, with ONE filled button for the next step and quieter buttons for the rest. The list polls every 5 seconds.
 */
export function TableRequestsPanel() {
  const queryClient = useQueryClient();
  const { openOrderDetail } = useUIStore();

  const [rejectModalRequest, setRejectModalRequest] = useState<OrderChangeRequest | null>(null);
  const [rejectReason, setRejectReason] = useState('');
  const [rejectError, setRejectError] = useState<string | null>(null);
  const [billSessionId, setBillSessionId] = useState<string | null>(null);

  // The restaurant's id is in every key: after a workspace switch the previous restaurant's requests are never shown.
  const businessId = useWorkspaceStore((s) => s.currentWorkspace?.id);
  const tableRequestsList = useQuery({ ...tableRequestsQuery(businessId), refetchInterval: 5000 });
  const orderRequestsQuery = useQuery({ ...orderChangeRequestsQuery(businessId), refetchInterval: 5000 });

  const invalidate = () => {
    queryClient.invalidateQueries({ queryKey: ['table-service-requests'] });
    queryClient.invalidateQueries({ queryKey: ['open-table-sessions'] });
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

  const tableRequests = tableRequestsList.data ?? [];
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
    <section className="rounded-xl border border-line bg-paper" aria-labelledby="table-requests-title" data-testid="table-requests">
      <div className="flex items-center justify-between gap-3 border-b border-line px-4 py-3">
        <h2 id="table-requests-title" className="text-base font-semibold text-ink">Table and order requests</h2>
        <span className="rounded-md bg-warning-soft px-2 py-0.5 text-sm font-semibold tabular-nums text-warning" aria-label={`${totalCount} waiting`}>
          {totalCount}
        </span>
      </div>

      <ul className="divide-y divide-line">
        {tableRequests.map((request) => {
          const isBill = request.type === 'request_bill';
          const acknowledged = request.status !== 'requested';
          return (
            <li key={request.id} className="flex flex-col gap-3 px-4 py-3 sm:flex-row sm:items-center sm:justify-between" data-testid="table-request-row">
              <div className="min-w-0">
                <RequestMeta table={request.tableNumber} at={request.requestedAt} />
                <p className="mt-0.5 font-semibold text-ink">{tableServiceLabel(request)}</p>
                {formatReason(request.reason) && <p className="mt-0.5 text-sm text-ink-muted">{formatReason(request.reason)}</p>}
              </div>
              <div className="flex shrink-0 flex-wrap gap-2">
                {isBill && (
                  <Button
                    variant={acknowledged ? 'default' : 'outline'}
                    className="min-h-11"
                    disabled={!request.tableSessionId}
                    onClick={() => setBillSessionId(request.tableSessionId ?? null)}
                  >
                    Review bill
                  </Button>
                )}
                {!acknowledged && (
                  <Button className="min-h-11" disabled={ackTable.isPending} onClick={() => ackTable.mutate(request.id)}>
                    Acknowledge
                  </Button>
                )}
                <Button
                  variant={acknowledged && !isBill ? 'default' : 'outline'}
                  className="min-h-11"
                  disabled={resTable.isPending}
                  onClick={() => resTable.mutate(request.id)}
                >
                  Resolve
                </Button>
              </div>
            </li>
          );
        })}

        {orderRequests.map((request) => (
          <li key={request.id} className="flex flex-col gap-3 px-4 py-3" data-testid="order-request-row">
            <div className="min-w-0">
              <RequestMeta table={request.tableNumber} order={request.orderNumber || 'OP-ORDER'} at={request.requestedAt} />
              <p className={`mt-0.5 font-semibold ${request.type === 'change_order' ? 'text-ink' : 'text-danger'}`}>
                {request.type === 'change_order' ? 'Customer change request' : 'Cancellation requested'}
              </p>
              {request.type !== 'change_order' && <p className="mt-0.5 text-sm font-medium text-ink">{formatCancelReason(request.reasonCode)}</p>}
              {request.customerNote && (
                <blockquote className="mt-1.5 border-l-2 border-line-strong pl-3 text-sm text-ink">&ldquo;{request.customerNote}&rdquo;</blockquote>
              )}
              <p className="mt-1.5 text-sm text-ink-muted">
                Order status: <strong className="font-semibold text-ink">{formatOrderStatus(request.orderStatus)}</strong>
              </p>
            </div>

            <div className="flex flex-wrap items-center gap-2">
              {request.status === 'requested' && (
                <Button className="min-h-11" disabled={ackOrder.isPending} onClick={() => ackOrder.mutate(request.id)}>
                  Acknowledge
                </Button>
              )}
              {request.status === 'acknowledged' && (
                <>
                  <Button className="min-h-11" disabled={resOrder.isPending} onClick={() => resOrder.mutate(request.id)}>
                    Resolve
                  </Button>
                  <Button
                    variant="outline"
                    className="min-h-11 border-danger/40 text-danger hover:bg-danger-soft"
                    disabled={rejectOrder.isPending}
                    onClick={() => handleOpenRejectModal(request)}
                  >
                    Reject
                  </Button>
                </>
              )}
              <Button variant="ghost" className="min-h-11 sm:ml-auto" onClick={() => openOrderDetail(request.orderId)}>
                Open order
              </Button>
            </div>
          </li>
        ))}
      </ul>

      <TableBillDialog sessionId={billSessionId} open={Boolean(billSessionId)} onClose={() => setBillSessionId(null)} />

      <Dialog open={Boolean(rejectModalRequest)} onOpenChange={(open) => !open && setRejectModalRequest(null)}>
        <DialogContent className="max-w-md">
          <DialogHeader>
            <DialogTitle className="text-lg font-semibold text-ink">Reject customer request</DialogTitle>
            <DialogDescription className="text-sm text-ink-muted">
              Table {rejectModalRequest?.tableNumber || '—'} · {rejectModalRequest?.orderNumber || 'Order'}
            </DialogDescription>
          </DialogHeader>

          <form onSubmit={handleConfirmReject} noValidate className="space-y-4">
            <div>
              <label htmlFor="reject-reason-textarea" className="mb-1.5 block text-sm font-medium text-ink">
                Reason for rejection <span className="text-danger" aria-hidden="true">*</span>
              </label>
              <textarea
                id="reject-reason-textarea"
                value={rejectReason}
                onChange={(e) => setRejectReason(e.target.value)}
                placeholder="e.g. Order is already being prepared."
                rows={3}
                maxLength={300}
                aria-invalid={Boolean(rejectError)}
                aria-describedby={rejectError ? 'reject-reason-error reject-reason-help' : 'reject-reason-help'}
                className="w-full resize-none rounded-lg border border-line-strong bg-paper p-3 text-base text-ink focus:outline-none focus:ring-2 focus:ring-accent sm:text-sm"
                autoFocus
              />
              <p id="reject-reason-help" className="mt-1.5 text-sm text-ink-muted">The customer at the table sees this reason.</p>
              {rejectError && <p id="reject-reason-error" role="alert" className="mt-1.5 text-sm font-medium text-danger">{rejectError}</p>}
            </div>

            <div className="flex justify-end gap-2 border-t border-line pt-3">
              <Button type="button" variant="ghost" className="min-h-11" onClick={() => setRejectModalRequest(null)}>
                Cancel
              </Button>
              <Button type="submit" variant="destructive" className="min-h-11" disabled={rejectOrder.isPending}>
                {rejectOrder.isPending ? 'Rejecting…' : 'Reject request'}
              </Button>
            </div>
          </form>
        </DialogContent>
      </Dialog>
    </section>
  );
}
