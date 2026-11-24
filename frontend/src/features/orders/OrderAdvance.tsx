import { useState, type ReactNode } from 'react';
import { toast } from 'sonner';
import type { Order } from '../../types';
import { formatPKR } from '../../lib/utils';
import { Button } from '../../components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '../../components/ui/dialog';
import { isDineInUnpaidCash, isPaymentHold, nextBoardAction } from './orderActionPolicy';

/** The server actions the list needs. They are the same ones the board uses, so every rule (payment holds, history, wallet) is the server's. */
export interface OrderAdvanceMutations {
  confirmOrderAsync: (id: string) => Promise<unknown>;
  unconfirmOrderAsync: (input: { id: string; reason: string }) => Promise<unknown>;
  startPreparingAsync: (id: string) => Promise<unknown>;
  markReadyAsync: (id: string) => Promise<unknown>;
  completeOrderAsync: (id: string) => Promise<unknown>;
}

const completionCopy = (order: Order | null): [string, string] =>
  order?.fulfillmentType === 'dine_in'
    ? ['Confirm this order has been served?', 'Mark served']
    : order?.fulfillmentType === 'pickup'
      ? ['Confirm this order has been collected?', 'Mark collected']
      : ['Confirm this order has been delivered?', 'Mark delivered'];

/**
 * One button per order that does the next step, with the same two confirmations the board asks for (confirming a new
 * order and finishing one). The dialogs it needs are returned as `dialogs`: render them once, next to the list.
 */
export function useOrderAdvance(mutations: OrderAdvanceMutations, role: string): {
  advance: (order: Order) => void;
  busyOrderId: string | null;
  dialogs: ReactNode;
} {
  const [busyOrderId, setBusyOrderId] = useState<string | null>(null);
  const [orderToConfirm, setOrderToConfirm] = useState<Order | null>(null);
  const [orderToComplete, setOrderToComplete] = useState<Order | null>(null);
  const [pending, setPending] = useState(false);

  const run = async (order: Order, work: () => Promise<void>, failure: string) => {
    setBusyOrderId(order.id);
    try {
      await work();
    } catch (err: any) {
      toast.error(err?.message || failure);
    } finally {
      setBusyOrderId(null);
    }
  };

  const advance = (order: Order) => {
    const next = nextBoardAction(order);
    if (!next) return;

    if (next.key === 'confirm') {
      setOrderToConfirm(order);
    } else if (next.key === 'start_preparing') {
      void run(order, async () => {
        await mutations.startPreparingAsync(order.id);
        toast.success(`Order ${order.orderNumber} is in the kitchen`);
      }, 'Failed to start preparation');
    } else if (next.key === 'mark_ready') {
      void run(order, async () => {
        await mutations.markReadyAsync(order.id);
        toast.success(`Order ${order.orderNumber} is ready`);
      }, 'Failed to mark the order ready');
    } else if (isDineInUnpaidCash(order)) {
      toast.error('Collect the cash for this dine-in order first, then mark it served.');
    } else {
      setOrderToComplete(order);
    }
  };

  const confirmOrder = async () => {
    if (!orderToConfirm) return;
    const target = orderToConfirm;
    try {
      setPending(true);
      await mutations.confirmOrderAsync(target.id);
      setOrderToConfirm(null);
      toast.success(`Order ${target.orderNumber} confirmed`, {
        duration: 8000,
        action: role !== 'operator' ? {
          label: 'Undo',
          onClick: async () => {
            try {
              await mutations.unconfirmOrderAsync({ id: target.id, reason: 'Quick undo from the orders list' });
              toast.success(`Order ${target.orderNumber} returned to New`);
            } catch (err: any) {
              toast.error(err?.message || 'Could not undo the confirmation');
            }
          },
        } : undefined,
      });
    } catch (err: any) {
      toast.error(err?.message || 'Failed to confirm the order');
    } finally {
      setPending(false);
    }
  };

  const completeOrder = async () => {
    if (!orderToComplete) return;
    const target = orderToComplete;
    try {
      setPending(true);
      await mutations.completeOrderAsync(target.id);
      toast.success(`Order ${target.orderNumber} completed`);
      setOrderToComplete(null);
    } catch (err: any) {
      toast.error(err?.message || 'Failed to complete the order');
    } finally {
      setPending(false);
    }
  };

  const dialogs = (
    <>
      <Dialog open={Boolean(orderToConfirm)} onOpenChange={(open) => !open && setOrderToConfirm(null)}>
        <DialogContent className="max-w-md p-6 rounded-2xl">
          <DialogHeader>
            <DialogTitle className="text-lg font-semibold text-ink">Confirm order {orderToConfirm?.orderNumber}</DialogTitle>
            <DialogDescription className="mt-1 text-sm text-ink-muted">
              Confirm the order for <strong>{orderToConfirm?.customerName || 'Walk-in'}</strong> ({formatPKR(orderToConfirm?.total || 0)}). The kitchen can then start on it.
            </DialogDescription>
          </DialogHeader>
          <DialogFooter className="gap-2 pt-4 sm:gap-0">
            <Button variant="outline" size="sm" onClick={() => setOrderToConfirm(null)}>Cancel</Button>
            <Button size="sm" disabled={pending} onClick={() => void confirmOrder()}>{pending ? 'Confirming…' : 'Yes, confirm order'}</Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>

      <Dialog open={Boolean(orderToComplete)} onOpenChange={(open) => !open && setOrderToComplete(null)}>
        <DialogContent className="max-w-md p-6 rounded-2xl">
          <DialogHeader>
            <DialogTitle className="text-lg font-semibold text-ink">{completionCopy(orderToComplete)[0]}</DialogTitle>
            <DialogDescription className="mt-1 text-sm text-ink-muted">This finishes order {orderToComplete?.orderNumber}.</DialogDescription>
          </DialogHeader>
          <DialogFooter className="gap-2 pt-4 sm:gap-0">
            <Button variant="outline" size="sm" onClick={() => setOrderToComplete(null)}>Cancel</Button>
            <Button size="sm" disabled={pending} onClick={() => void completeOrder()}>{pending ? 'Updating…' : completionCopy(orderToComplete)[1]}</Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>
    </>
  );

  return { advance, busyOrderId, dialogs };
}

/** The label and look of the button in a list row, or null when the order has no next step (it is finished, or held for a payment). */
export function listAdvanceLabel(order: Order): { label: string; kind: 'advance' | 'payment' } | null {
  const next = nextBoardAction(order);
  if (next) return { label: next.label, kind: 'advance' };

  return isPaymentHold(order) && order.status !== 'cancelled' && order.status !== 'completed' ? { label: 'Check payment', kind: 'payment' } : null;
}
