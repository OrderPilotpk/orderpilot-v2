import { useEffect, useRef } from 'react';
import { useOrders } from './useOrders';
import { useInbox } from './useInbox';
import { soundAlertService } from '../services/soundAlert.service';

/**
 * Custom hook to listen to real-time order arrivals and customer takeover requests,
 * triggering spoken audio alerts when enabled.
 */
export function useSoundAlerts() {
  const { orders } = useOrders({ limit: 100 });
  // Preserve the alert baseline without enabling a global polling timer.
  const { conversations } = useInbox({ polling: false });

  const isOrdersInitializedRef = useRef(false);
  const isConvsInitializedRef = useRef(false);
  const knownOrderPaymentStatusesRef = useRef<Map<string, string>>(new Map());
  const knownHumanConversationIdsRef = useRef<Set<string>>(new Set());

  // Handle Order Alerts & Payment Verification Alerts
  useEffect(() => {
    if (!orders) return;

    if (!isOrdersInitializedRef.current) {
      // Record initial baseline without firing sound on app start
      orders.forEach((o) => {
        knownOrderPaymentStatusesRef.current.set(o.id, o.paymentStatus || 'pending');
      });
      isOrdersInitializedRef.current = true;
      return;
    }

    let shouldAlertPaymentVerification = false;
    let dineInTableToAlert: string | null = null;
    let shouldAlertNewOrder = false;

    for (const order of orders) {
      const prevPaymentStatus = knownOrderPaymentStatusesRef.current.get(order.id);
      const currentPaymentStatus = order.paymentStatus || 'pending';

      if (prevPaymentStatus === undefined) {
        // 1. Brand new order never observed before
        knownOrderPaymentStatusesRef.current.set(order.id, currentPaymentStatus);

        if (currentPaymentStatus === 'verification_pending') {
          shouldAlertPaymentVerification = true;
        } else if (currentPaymentStatus === 'awaiting_receipt') {
          // Awaiting receipt is silent on creation (no sound/alert)
        } else if (order.tableNumber || order.source === 'qr_menu') {
          dineInTableToAlert = order.tableNumber || '1';
        } else {
          shouldAlertNewOrder = true;
        }
      } else if (prevPaymentStatus !== currentPaymentStatus) {
        // 2. Existing order transitioned payment status
        knownOrderPaymentStatusesRef.current.set(order.id, currentPaymentStatus);

        if (currentPaymentStatus === 'verification_pending' && prevPaymentStatus !== 'verification_pending') {
          shouldAlertPaymentVerification = true;
        }
      }
    }

    // Priority: Payment verification > Dine-In Table Order alert > Regular new-order alert
    if (shouldAlertPaymentVerification) {
      soundAlertService.triggerPaymentVerificationAlert();
    } else if (dineInTableToAlert !== null) {
      soundAlertService.triggerDineInOrderAlert(dineInTableToAlert);
    } else if (shouldAlertNewOrder) {
      soundAlertService.triggerNewOrderAlert();
    }
  }, [orders]);

  // Handle Customer Attention Alerts
  useEffect(() => {
    if (!conversations) return;

    const currentHumanConvs = conversations.filter(
      (c: any) =>
        c.mode === 'human' ||
        c.requiresHuman ||
        c.human_takeover === true ||
        c.isTakeoverActive === true ||
        c.aiStatus === 'needs_attention'
    );

    if (!isConvsInitializedRef.current) {
      // Record initial baseline without firing sound on app start
      currentHumanConvs.forEach((c: any) => knownHumanConversationIdsRef.current.add(c.id));
      isConvsInitializedRef.current = true;
      return;
    }

    let newlyRequiresAttention = false;
    for (const conv of currentHumanConvs) {
      if (!knownHumanConversationIdsRef.current.has(conv.id)) {
        knownHumanConversationIdsRef.current.add(conv.id);
        newlyRequiresAttention = true;
      }
    }

    if (newlyRequiresAttention) {
      soundAlertService.triggerCustomerAttentionAlert();
    }
  }, [conversations]);
}
