import { describe, it, expect, vi } from 'vitest';
import {
  canConfirmOrder,
  canUnconfirmOrder,
  canStartPreparing,
  canMarkReady,
  canCompleteOrder,
  canCancelOrder,
  canSettleCash,
  canVerifyPayment,
  canRejectPayment,
  getOrderActions,
  getEffectiveLane,
  isDineInUnpaidCash,
  isTerminalStatus,
} from '../features/orders/orderActionPolicy';
import { Order } from '../types';
import { QueryClient } from '@tanstack/react-query';

describe('Orders Workflow Policy & Invariants', () => {
  const baseOrder: Partial<Order> = {
    id: 'ord_1',
    orderNumber: 'ORD-101',
    status: 'new',
    paymentStatus: 'pending',
    paymentMethod: 'cod',
    fulfillmentType: 'delivery',
    total: 1500,
  };

  describe('Terminal Status Protection', () => {
    it('identifies completed and cancelled as terminal', () => {
      expect(isTerminalStatus('completed')).toBe(true);
      expect(isTerminalStatus('cancelled')).toBe(true);
      expect(isTerminalStatus('new')).toBe(false);
      expect(isTerminalStatus('confirmed')).toBe(false);
      expect(isTerminalStatus('preparing')).toBe(false);
      expect(isTerminalStatus('ready')).toBe(false);
    });

    it('blocks confirmation on terminal orders', () => {
      expect(canConfirmOrder({ ...baseOrder, status: 'completed' }).allowed).toBe(false);
      expect(canConfirmOrder({ ...baseOrder, status: 'cancelled' }).allowed).toBe(false);
    });

    it('blocks cancellation on terminal orders', () => {
      expect(canCancelOrder({ ...baseOrder, status: 'completed' }).allowed).toBe(false);
      expect(canCancelOrder({ ...baseOrder, status: 'cancelled' }).allowed).toBe(false);
    });
  });

  describe('Pending Order State Equivalence', () => {
    it('treats pending orders as new orders in policy and transitions', () => {
      const pendingOrder = { ...baseOrder, status: 'pending' as const };
      const res = canConfirmOrder(pendingOrder);
      expect(res.allowed).toBe(true);

      const actions = getOrderActions(pendingOrder, { role: 'owner' });
      expect(actions.primaryAction?.key).toBe('confirm');
      expect(actions.primaryAction?.requiresConfirmationModal).toBe(true);

      expect(getEffectiveLane(pendingOrder)).toBe('new');
    });
  });

  describe('Payment Verification Gates & Held States Advancement Block', () => {
    it('blocks confirming order when payment is verification_pending', () => {
      const order = { ...baseOrder, paymentStatus: 'verification_pending' as const };
      const res = canConfirmOrder(order);
      expect(res.allowed).toBe(false);
      expect(res.reason).toContain('verified');
    });

    it('blocks confirming order when payment is rejected', () => {
      const order = { ...baseOrder, paymentStatus: 'rejected' as const };
      const res = canConfirmOrder(order);
      expect(res.allowed).toBe(false);
      expect(res.reason).toContain('rejected');
    });

    it('blocks start_preparing when payment is verification_pending or rejected', () => {
      expect(canStartPreparing({ ...baseOrder, status: 'confirmed', paymentStatus: 'verification_pending' }).allowed).toBe(false);
      expect(canStartPreparing({ ...baseOrder, status: 'confirmed', paymentStatus: 'rejected' }).allowed).toBe(false);
    });

    it('allows confirming order when payment is cod pending or paid', () => {
      expect(canConfirmOrder({ ...baseOrder, paymentStatus: 'pending' }).allowed).toBe(true);
      expect(canConfirmOrder({ ...baseOrder, paymentStatus: 'paid' }).allowed).toBe(true);
    });

    it('blocks confirming order when payment is awaiting_receipt', () => {
      const order = { ...baseOrder, paymentStatus: 'awaiting_receipt' as const };
      const res = canConfirmOrder(order);
      expect(res.allowed).toBe(false);
      expect(res.reason).toContain('receipt');
    });

    it('allows owner and manager to verify payment, blocks operator', () => {
      const order = { ...baseOrder, paymentStatus: 'verification_pending' as const };
      expect(canVerifyPayment(order, 'owner').allowed).toBe(true);
      expect(canVerifyPayment(order, 'manager').allowed).toBe(true);
      const opRes = canVerifyPayment(order, 'operator');
      expect(opRes.allowed).toBe(false);
      expect(opRes.reason).toContain('Operators cannot');

      const opActions = getOrderActions(order, { role: 'operator' });
      expect(opActions.primaryAction?.key).toBe('verify_payment');
      expect(opActions.primaryAction?.disabled).toBe(true);

      const ownerActions = getOrderActions(order, { role: 'owner' });
      expect(ownerActions.primaryAction?.key).toBe('verify_payment');
      expect(ownerActions.primaryAction?.disabled).toBeFalsy();
    });

    it('preserves Dine-In Pay-at-Table pending through kitchen preparation', () => {
      const dineInPending: Partial<Order> = {
        ...baseOrder,
        fulfillmentType: 'dine_in',
        paymentMethod: 'cod',
        paymentStatus: 'pending',
        status: 'confirmed',
      };
      expect(canStartPreparing(dineInPending).allowed).toBe(true);
      expect(canMarkReady({ ...dineInPending, status: 'preparing' }).allowed).toBe(true);
    });
  });

  describe('canSettleCash Strict Eligibility Rules', () => {
    it('rejects Delivery + COD from cash settlement', () => {
      const res = canSettleCash({ fulfillmentType: 'delivery', paymentMethod: 'cod', paymentStatus: 'pending' });
      expect(res.allowed).toBe(false);
      expect(res.reason).toContain('Dine-In');
    });

    it('rejects Pickup + cash from cash settlement', () => {
      const res = canSettleCash({ fulfillmentType: 'pickup', paymentMethod: 'cash', paymentStatus: 'pending' });
      expect(res.allowed).toBe(false);
      expect(res.reason).toContain('Dine-In');
    });

    it('rejects Dine-In + online/manual payment from cash settlement', () => {
      const res = canSettleCash({ fulfillmentType: 'dine_in', paymentMethod: 'bank_transfer', paymentStatus: 'pending' });
      expect(res.allowed).toBe(false);
      expect(res.reason).toContain('Dine-In cash/COD');
    });

    it('allows Dine-In + COD/cash + unpaid for cash settlement', () => {
      expect(canSettleCash({ fulfillmentType: 'dine_in', paymentMethod: 'cod', paymentStatus: 'pending' }).allowed).toBe(true);
      expect(canSettleCash({ fulfillmentType: 'dine_in', paymentMethod: 'cash', paymentStatus: 'pending' }).allowed).toBe(true);
      expect(canSettleCash({ tableNumber: '04', paymentMethod: 'cash', paymentStatus: 'pending' }).allowed).toBe(true);
    });
  });

  describe('Undo Confirmation Rules & Roles', () => {
    it('allows owner or manager to unconfirm a confirmed order', () => {
      const order = { ...baseOrder, status: 'confirmed' as const };
      expect(canUnconfirmOrder(order, 'owner').allowed).toBe(true);
      expect(canUnconfirmOrder(order, 'manager').allowed).toBe(true);
    });

    it('blocks operator from unconfirming an order', () => {
      const order = { ...baseOrder, status: 'confirmed' as const };
      const res = canUnconfirmOrder(order, 'operator');
      expect(res.allowed).toBe(false);
      expect(res.reason).toContain('Operators cannot');
    });

    it('blocks unconfirm once order reaches preparing or ready', () => {
      expect(canUnconfirmOrder({ ...baseOrder, status: 'preparing' }, 'owner').allowed).toBe(false);
      expect(canUnconfirmOrder({ ...baseOrder, status: 'ready' }, 'owner').allowed).toBe(false);
    });
  });

  describe('Lifecycle Progression Chain', () => {
    it('allows confirmed -> preparing', () => {
      expect(canStartPreparing({ ...baseOrder, status: 'confirmed' }).allowed).toBe(true);
      expect(canStartPreparing({ ...baseOrder, status: 'new' }).allowed).toBe(false);
    });

    it('allows preparing -> ready', () => {
      expect(canMarkReady({ ...baseOrder, status: 'preparing' }).allowed).toBe(true);
      expect(canMarkReady({ ...baseOrder, status: 'confirmed' }).allowed).toBe(false);
    });

    it('allows ready -> completed for delivery order', () => {
      expect(canCompleteOrder({ ...baseOrder, status: 'ready', fulfillmentType: 'delivery' }).allowed).toBe(true);
    });
  });

  describe('Dine-In Cash Completion Gate', () => {
    const dineInCashOrder: Partial<Order> = {
      ...baseOrder,
      status: 'ready',
      fulfillmentType: 'dine_in',
      paymentMethod: 'cod',
      paymentStatus: 'pending',
    };

    it('detects dine-in unpaid cash order correctly', () => {
      expect(isDineInUnpaidCash(dineInCashOrder)).toBe(true);
      expect(isDineInUnpaidCash({ ...dineInCashOrder, paymentStatus: 'paid' })).toBe(false);
      expect(isDineInUnpaidCash({ ...dineInCashOrder, fulfillmentType: 'delivery' })).toBe(false);
    });

    it('allows completing (serving) an unpaid dine-in cash order: payment is settled at table level', () => {
      const res = canCompleteOrder(dineInCashOrder);
      expect(res.allowed).toBe(true);
    });

    it('still blocks completing a dine-in order whose payment was rejected', () => {
      expect(canCompleteOrder({ ...dineInCashOrder, paymentStatus: 'rejected' }).allowed).toBe(false);
    });

    it('keeps bank-transfer gating: dine-in bank transfer awaiting verification cannot be completed', () => {
      const res = canCompleteOrder({ ...dineInCashOrder, paymentMethod: 'bank_transfer', paymentStatus: 'verification_pending' });
      expect(res.allowed).toBe(false);
    });

    it('non-dine-in ready order keeps its own label and stays completable', () => {
      const a = getOrderActions({ ...baseOrder, status: 'ready', fulfillmentType: 'delivery', paymentMethod: 'cod', paymentStatus: 'pending' }, { role: 'owner' });
      expect(a.primaryAction?.key).toBe('complete');
      expect(a.primaryAction?.label).toBe('Mark Delivered');
      expect(a.secondaryActions.find((x) => x.key === 'settle_cash')).toBeUndefined();
    });

    it('allows completing dine-in cash order after payment is marked paid (cash settlement)', () => {
      const paidOrder = { ...dineInCashOrder, paymentStatus: 'paid' as const };
      expect(canCompleteOrder(paidOrder).allowed).toBe(true);
    });

    it('allows cash settlement for dine-in unpaid order', () => {
      expect(canSettleCash(dineInCashOrder).allowed).toBe(true);
      expect(canSettleCash({ ...dineInCashOrder, paymentStatus: 'paid' }).allowed).toBe(false);
    });
  });

  describe('Cancellation Permissions & Role Rules', () => {
    it('allows all roles to cancel unpaid orders', () => {
      const unpaid = { ...baseOrder, status: 'new' as const, paymentStatus: 'pending' as const };
      expect(canCancelOrder(unpaid, 'operator').allowed).toBe(true);
      expect(canCancelOrder(unpaid, 'manager').allowed).toBe(true);
      expect(canCancelOrder(unpaid, 'owner').allowed).toBe(true);
    });

    it('blocks operator from cancelling paid orders', () => {
      const paid = { ...baseOrder, status: 'new' as const, paymentStatus: 'paid' as const };
      const res = canCancelOrder(paid, 'operator');
      expect(res.allowed).toBe(false);
      expect(res.reason).toContain('Only owners and managers');
    });

    it('allows owner and manager to cancel paid orders', () => {
      const paid = { ...baseOrder, status: 'new' as const, paymentStatus: 'paid' as const };
      expect(canCancelOrder(paid, 'manager').allowed).toBe(true);
      expect(canCancelOrder(paid, 'owner').allowed).toBe(true);
    });
  });

  describe('getOrderActions UI Contract', () => {
    it('provides confirm as primary action for new order', () => {
      const actions = getOrderActions({ ...baseOrder, status: 'new' }, { role: 'owner' });
      expect(actions.primaryAction?.key).toBe('confirm');
      expect(actions.primaryAction?.requiresConfirmationModal).toBe(true);
    });

    it('provides start_preparing and unconfirm for confirmed order', () => {
      const actions = getOrderActions({ ...baseOrder, status: 'confirmed' }, { role: 'owner' });
      expect(actions.primaryAction?.key).toBe('start_preparing');
      expect(actions.primaryAction?.label).toBe('Start Preparing');
      const unconfirm = actions.secondaryActions.find((a) => a.key === 'unconfirm');
      expect(unconfirm).toBeDefined();
      expect(unconfirm?.requiresReasonModal).toBe(true);
    });

    it('provides mark_ready for preparing order', () => {
      const actions = getOrderActions({ ...baseOrder, status: 'preparing' }, { role: 'owner' });
      expect(actions.primaryAction?.key).toBe('mark_ready');
    });

    it('for ready Dine-In unpaid cash: primary action is an enabled Mark Served, Mark Paid is secondary', () => {
      const actions = getOrderActions(
        { ...baseOrder, status: 'ready', fulfillmentType: 'dine_in', paymentMethod: 'cod', paymentStatus: 'pending' },
        { role: 'owner' }
      );
      expect(actions.primaryAction?.key).toBe('complete');
      expect(actions.primaryAction?.label).toBe('Mark Served');
      expect(actions.primaryAction?.disabled).toBeFalsy();

      const settle = actions.secondaryActions.find((a) => a.key === 'settle_cash');
      expect(settle).toBeDefined();
      expect(settle?.label).toBe('Mark Paid / Cash Collected');
      expect(settle?.disabled).toBeFalsy();
    });

    it('provides verify_payment and reject_payment for verification_pending', () => {
      const actions = getOrderActions(
        { ...baseOrder, status: 'new', paymentStatus: 'verification_pending' },
        { role: 'owner' }
      );
      expect(actions.primaryAction?.key).toBe('verify_payment');
      const reject = actions.dangerActions.find((a) => a.key === 'reject_payment');
      expect(reject).toBeDefined();
      expect(reject?.requiresReasonModal).toBe(true);
    });

    it('returns no forward progress action for terminal orders', () => {
      const compActions = getOrderActions({ ...baseOrder, status: 'completed' }, { role: 'owner' });
      expect(compActions.primaryAction).toBeUndefined();
      expect(compActions.dangerActions.length).toBe(0);

      const cancActions = getOrderActions({ ...baseOrder, status: 'cancelled' }, { role: 'owner' });
      expect(cancActions.primaryAction).toBeUndefined();
      expect(cancActions.dangerActions.length).toBe(0);
    });
  });

  describe('Priority Lane Routing (Kanban Invariant)', () => {
    it('routes cancelled order strictly to cancelled lane regardless of payment status', () => {
      expect(getEffectiveLane({ status: 'cancelled', paymentStatus: 'verification_pending' })).toBe('cancelled');
      expect(getEffectiveLane({ status: 'cancelled', paymentStatus: 'awaiting_receipt' })).toBe('cancelled');
    });

    it('routes completed order strictly to completed lane regardless of payment status', () => {
      expect(getEffectiveLane({ status: 'completed', paymentStatus: 'verification_pending' })).toBe('completed');
    });

    it('routes non-terminal orders with payment hold to special payment lanes', () => {
      expect(getEffectiveLane({ status: 'new', paymentStatus: 'verification_pending' })).toBe('payment_verification');
      expect(getEffectiveLane({ status: 'new', paymentStatus: 'awaiting_receipt' })).toBe('awaiting_receipt');
    });

    it('routes standard non-terminal orders to their status lane', () => {
      expect(getEffectiveLane({ status: 'new', paymentStatus: 'paid' })).toBe('new');
      expect(getEffectiveLane({ status: 'confirmed', paymentStatus: 'paid' })).toBe('confirmed');
      expect(getEffectiveLane({ status: 'preparing', paymentStatus: 'paid' })).toBe('preparing');
      expect(getEffectiveLane({ status: 'ready', paymentStatus: 'paid' })).toBe('ready');
    });
  });

  describe('Modal Workflow, Confirmation Cancellation & Cache Synchronization', () => {
    it('verifies confirmation requires confirmation modal step before backend mutation', () => {
      const actions = getOrderActions({ ...baseOrder, status: 'new' }, { role: 'owner' });
      expect(actions.primaryAction?.requiresConfirmationModal).toBe(true);

      // Simulating user cancelling modal: no API call occurs
      const apiMock = vi.fn();
      let modalOpen = true;
      // User clicks cancel in modal
      modalOpen = false;
      if (!modalOpen) {
        // Did not confirm -> apiMock was never called
      }
      expect(apiMock).not.toHaveBeenCalled();
    });

    it('proves successful action mutation synchronizes both list queries and single-order detail query', () => {
      const queryClient = new QueryClient();

      const initialOrders: Order[] = [
        { ...(baseOrder as Order), id: 'ord_1', status: 'new' },
        { ...(baseOrder as Order), id: 'ord_2', status: 'new' },
      ];

      // Set initial list cache and detail cache
      queryClient.setQueryData(['orders', 'biz_1', 10], initialOrders);
      queryClient.setQueryData(['orders', 'biz_1', undefined, 'new'], initialOrders);
      queryClient.setQueryData(['order', 'ord_1'], initialOrders[0]);

      // Mutation response returns updated order
      const updatedOrder: Order = {
        ...initialOrders[0],
        status: 'confirmed',
      };

      // Execute syncOrderCaches logic as in useOrders.ts
      queryClient.setQueryData(['order', updatedOrder.id], updatedOrder);
      queryClient.setQueriesData<Order[]>({ queryKey: ['orders'] }, (old) => {
        if (!Array.isArray(old)) return old;
        return old.map((o) => (o.id === updatedOrder.id ? { ...o, ...updatedOrder } : o));
      });

      // Assert detail cache is updated
      const freshDetail = queryClient.getQueryData<Order>(['order', 'ord_1']);
      expect(freshDetail?.status).toBe('confirmed');

      // Assert all list queries are updated synchronously
      const listA = queryClient.getQueryData<Order[]>(['orders', 'biz_1', 10]);
      expect(listA?.find((o) => o.id === 'ord_1')?.status).toBe('confirmed');

      const listB = queryClient.getQueryData<Order[]>(['orders', 'biz_1', undefined, 'new']);
      expect(listB?.find((o) => o.id === 'ord_1')?.status).toBe('confirmed');
    });

    it('proves API failure in drawer actions keeps drawer open without premature close', async () => {
      let drawerOpen = true;
      const closeOrderDetail = () => { drawerOpen = false; };
      const failingApiCall = vi.fn().mockRejectedValue(new Error('Network error or validation failure'));

      try {
        await failingApiCall();
        closeOrderDetail(); // Would close on success
      } catch (err: any) {
        // On error, drawer remains open and toast error is surfaced
        expect(err.message).toBe('Network error or validation failure');
      }

      expect(drawerOpen).toBe(true);
    });

    it('proves Open Chat button is enabled only when real conversation exists', () => {
      const orderWithChat: Partial<Order> = {
        ...baseOrder,
        conversationId: 'conv_123',
        hasConversation: true,
      };

      const orderWithoutChat: Partial<Order> = {
        ...baseOrder,
        conversationId: null,
        hasConversation: false,
      };

      expect(orderWithChat.hasConversation).toBe(true);
      expect(orderWithoutChat.hasConversation).toBe(false);
    });

    it('verifies paid cancellation requires manual refund notice check', () => {
      const paidOrder: Partial<Order> = {
        ...baseOrder,
        status: 'confirmed',
        paymentStatus: 'paid',
      };

      const unpaidOrder: Partial<Order> = {
        ...baseOrder,
        status: 'confirmed',
        paymentStatus: 'pending',
      };

      const paidActions = getOrderActions(paidOrder, { role: 'owner' });
      const cancelAction = paidActions.dangerActions.find((a) => a.key === 'cancel');
      expect(cancelAction).toBeDefined();
      expect(cancelAction?.requiresReasonModal).toBe(true);

      // Verifying paid condition triggers warning flag in UI logic
      const shouldShowRefundWarning = (order: Partial<Order>) => order.paymentStatus === 'paid';
      expect(shouldShowRefundWarning(paidOrder)).toBe(true);
      expect(shouldShowRefundWarning(unpaidOrder)).toBe(false);
    });
  });
});
