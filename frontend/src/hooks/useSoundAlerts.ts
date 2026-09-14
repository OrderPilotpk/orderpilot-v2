import { useEffect, useRef } from 'react';
import { useOrders } from './useOrders';
import { useInbox } from './useInbox';
import { soundAlertService } from '../services/soundAlert.service';

/**
 * Custom hook to listen to real-time order arrivals and customer takeover requests,
 * triggering spoken audio alerts when enabled.
 */
export function useSoundAlerts() {
  const { orders } = useOrders();
  const { conversations } = useInbox();

  const isInitializedRef = useRef(false);
  const knownOrderIdsRef = useRef<Set<string>>(new Set());
  const knownHumanConversationIdsRef = useRef<Set<string>>(new Set());

  // Handle Order Alerts
  useEffect(() => {
    if (!orders || orders.length === 0) return;

    if (!isInitializedRef.current) {
      // Record initial baseline without firing sound on app start
      orders.forEach((o) => knownOrderIdsRef.current.add(o.id));
      return;
    }

    let newlyArrived = false;
    for (const order of orders) {
      if (!knownOrderIdsRef.current.has(order.id)) {
        knownOrderIdsRef.current.add(order.id);
        newlyArrived = true;
      }
    }

    if (newlyArrived) {
      soundAlertService.triggerNewOrderAlert();
    }
  }, [orders]);

  // Handle Customer Attention Alerts
  useEffect(() => {
    if (!conversations || conversations.length === 0) return;

    const currentHumanConvs = conversations.filter(
      (c: any) => c.mode === 'human' || c.requiresHuman || c.human_takeover === true
    );

    if (!isInitializedRef.current) {
      // Record initial baseline without firing sound on app start
      currentHumanConvs.forEach((c: any) => knownHumanConversationIdsRef.current.add(c.id));
      isInitializedRef.current = true;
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
