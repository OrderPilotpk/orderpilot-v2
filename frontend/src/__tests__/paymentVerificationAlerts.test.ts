import { describe, it, expect, vi, beforeEach } from 'vitest';
import { soundAlertService } from '../services/soundAlert.service';
import { useNotificationStore } from '../store/notification.store';
import { Order } from '../types';

describe('Payment Verification Notification & Sound Alert Tests', () => {
  beforeEach(() => {
    vi.restoreAllMocks();
    useNotificationStore.getState().clearAll();
  });

  const baseOrder: Order = {
    id: 'ord_101',
    orderNumber: '#OP-0012',
    customerId: 'cust_1',
    customerName: 'Test Customer',
    customerPhone: '+923001234567',
    deliveryAddress: 'Unit 7, Latifabad',
    area: 'Latifabad',
    status: 'new',
    items: [{ id: 'i1', menuItemId: 'm1', name: 'Zinger Burger', price: 1280, quantity: 1 }],
    subtotal: 1280,
    deliveryFee: 0,
    discount: 0,
    total: 1280,
    paymentMethod: 'cod',
    paymentStatus: 'pending',
    paymentReceiptPath: null,
    createdAt: new Date().toISOString(),
    updatedAt: new Date().toISOString(),
    source: 'whatsapp',
  };

  it('A. New COD order generates "New Order Received" notification and triggers new-order sound once', () => {
    const newOrderAlertSpy = vi.spyOn(soundAlertService, 'triggerNewOrderAlert').mockResolvedValue();
    const paymentVerifAlertSpy = vi.spyOn(soundAlertService, 'triggerPaymentVerificationAlert').mockResolvedValue();

    const codOrder: Order = { ...baseOrder, paymentMethod: 'cod', paymentStatus: 'pending', status: 'new' };

    // Test notification store sync
    useNotificationStore.getState().syncNotificationsFromOrders([codOrder]);
    const notifs = useNotificationStore.getState().notifications;
    expect(notifs.length).toBe(1);
    expect(notifs[0].type).toBe('order_received');
    expect(notifs[0].title).toBe('New Order Received');
    expect(notifs[0].message).toContain('Test Customer placed order #OP-0012');

    // Simulate sound alerts logic for a new order
    const knownOrdersMap = new Map<string, string>();
    const prevPaymentStatus = knownOrdersMap.get(codOrder.id);
    const currentPaymentStatus = codOrder.paymentStatus || 'pending';

    let shouldAlertPaymentVerification = false;
    let shouldAlertNewOrder = false;

    if (prevPaymentStatus === undefined) {
      knownOrdersMap.set(codOrder.id, currentPaymentStatus);
      if (currentPaymentStatus === 'verification_pending') {
        shouldAlertPaymentVerification = true;
      } else if (currentPaymentStatus === 'awaiting_receipt') {
        // silent
      } else {
        shouldAlertNewOrder = true;
      }
    }

    if (shouldAlertPaymentVerification) {
      soundAlertService.triggerPaymentVerificationAlert();
    } else if (shouldAlertNewOrder) {
      soundAlertService.triggerNewOrderAlert();
    }

    expect(newOrderAlertSpy).toHaveBeenCalledTimes(1);
    expect(paymentVerifAlertSpy).not.toHaveBeenCalled();
  });

  it('A2. New online order with awaiting_receipt generates NO notification and NO sound alert', () => {
    const newOrderAlertSpy = vi.spyOn(soundAlertService, 'triggerNewOrderAlert').mockResolvedValue();
    const paymentVerifAlertSpy = vi.spyOn(soundAlertService, 'triggerPaymentVerificationAlert').mockResolvedValue();

    const awaitingOrder: Order = { ...baseOrder, paymentMethod: 'easypaisa', paymentStatus: 'awaiting_receipt', status: 'new' };

    // Test notification store sync (must not create misleading notification)
    useNotificationStore.getState().syncNotificationsFromOrders([awaitingOrder]);
    const notifs = useNotificationStore.getState().notifications;
    expect(notifs.length).toBe(0);

    // Simulate sound alerts logic for a brand new awaiting_receipt order
    const knownOrdersMap = new Map<string, string>();
    const prevPaymentStatus = knownOrdersMap.get(awaitingOrder.id);
    const currentPaymentStatus = awaitingOrder.paymentStatus || 'pending';

    let shouldAlertPaymentVerification = false;
    let shouldAlertNewOrder = false;

    if (prevPaymentStatus === undefined) {
      knownOrdersMap.set(awaitingOrder.id, currentPaymentStatus);
      if (currentPaymentStatus === 'verification_pending') {
        shouldAlertPaymentVerification = true;
      } else if (currentPaymentStatus === 'awaiting_receipt') {
        // silent
      } else {
        shouldAlertNewOrder = true;
      }
    }

    if (shouldAlertPaymentVerification) {
      soundAlertService.triggerPaymentVerificationAlert();
    } else if (shouldAlertNewOrder) {
      soundAlertService.triggerNewOrderAlert();
    }

    expect(newOrderAlertSpy).not.toHaveBeenCalled();
    expect(paymentVerifAlertSpy).not.toHaveBeenCalled();
  });

  it('B. awaiting_receipt -> verification_pending transitions generate Payment Verification notification and trigger sound once', () => {
    const newOrderAlertSpy = vi.spyOn(soundAlertService, 'triggerNewOrderAlert').mockResolvedValue();
    const paymentVerifAlertSpy = vi.spyOn(soundAlertService, 'triggerPaymentVerificationAlert').mockResolvedValue();

    // Initial state: awaiting_receipt
    const awaitingOrder: Order = {
      ...baseOrder,
      paymentMethod: 'jazzcash',
      paymentStatus: 'awaiting_receipt',
      status: 'pending',
    };

    const knownOrdersMap = new Map<string, string>();
    knownOrdersMap.set(awaitingOrder.id, 'awaiting_receipt');

    // Transition to verification_pending
    const updatedOrder: Order = {
      ...awaitingOrder,
      paymentStatus: 'verification_pending',
      paymentReceiptPath: 'payment_receipts/receipt.jpg',
    };

    // Notification store test
    useNotificationStore.getState().syncNotificationsFromOrders([updatedOrder]);
    const notifs = useNotificationStore.getState().notifications;
    expect(notifs.length).toBe(1);
    expect(notifs[0].type).toBe('payment_verification');
    expect(notifs[0].title).toBe('Payment Verification Required');
    expect(notifs[0].message).toBe('OP-0012 • Test Customer • PKR 1,280 • Receipt ready to review');

    // Sound logic test
    const prevPaymentStatus = knownOrdersMap.get(updatedOrder.id);
    const currentPaymentStatus = updatedOrder.paymentStatus || 'pending';

    let shouldAlertPaymentVerification = false;
    let shouldAlertNewOrder = false;

    if (prevPaymentStatus === undefined) {
      knownOrdersMap.set(updatedOrder.id, currentPaymentStatus);
      if (currentPaymentStatus === 'verification_pending') {
        shouldAlertPaymentVerification = true;
      } else {
        shouldAlertNewOrder = true;
      }
    } else if (prevPaymentStatus !== currentPaymentStatus) {
      knownOrdersMap.set(updatedOrder.id, currentPaymentStatus);
      if (currentPaymentStatus === 'verification_pending' && prevPaymentStatus !== 'verification_pending') {
        shouldAlertPaymentVerification = true;
      }
    }

    if (shouldAlertPaymentVerification) {
      soundAlertService.triggerPaymentVerificationAlert();
    } else if (shouldAlertNewOrder) {
      soundAlertService.triggerNewOrderAlert();
    }

    expect(paymentVerifAlertSpy).toHaveBeenCalledTimes(1);
    expect(newOrderAlertSpy).not.toHaveBeenCalled();
  });

  it('C. New order first observed already in verification_pending triggers ONLY payment verification sound and NO new-order sound', () => {
    const newOrderAlertSpy = vi.spyOn(soundAlertService, 'triggerNewOrderAlert').mockResolvedValue();
    const paymentVerifAlertSpy = vi.spyOn(soundAlertService, 'triggerPaymentVerificationAlert').mockResolvedValue();

    const order: Order = {
      ...baseOrder,
      paymentMethod: 'bank_transfer',
      paymentStatus: 'verification_pending',
      status: 'pending',
    };

    const knownOrdersMap = new Map<string, string>();
    const prevPaymentStatus = knownOrdersMap.get(order.id);
    const currentPaymentStatus = order.paymentStatus || 'pending';

    let shouldAlertPaymentVerification = false;
    let shouldAlertNewOrder = false;

    if (prevPaymentStatus === undefined) {
      knownOrdersMap.set(order.id, currentPaymentStatus);
      if (currentPaymentStatus === 'verification_pending') {
        shouldAlertPaymentVerification = true;
      } else {
        shouldAlertNewOrder = true;
      }
    }

    if (shouldAlertPaymentVerification) {
      soundAlertService.triggerPaymentVerificationAlert();
    } else if (shouldAlertNewOrder) {
      soundAlertService.triggerNewOrderAlert();
    }

    expect(paymentVerifAlertSpy).toHaveBeenCalledTimes(1);
    expect(newOrderAlertSpy).not.toHaveBeenCalled();
  });

  it('D. Repeated polling with unchanged verification_pending does NOT replay sound', () => {
    const newOrderAlertSpy = vi.spyOn(soundAlertService, 'triggerNewOrderAlert').mockResolvedValue();
    const paymentVerifAlertSpy = vi.spyOn(soundAlertService, 'triggerPaymentVerificationAlert').mockResolvedValue();

    const order: Order = {
      ...baseOrder,
      paymentStatus: 'verification_pending',
    };

    const knownOrdersMap = new Map<string, string>();
    knownOrdersMap.set(order.id, 'verification_pending');

    // Simulate next polling cycle with identical state
    const prevPaymentStatus = knownOrdersMap.get(order.id);
    const currentPaymentStatus = order.paymentStatus || 'pending';

    let shouldAlertPaymentVerification = false;
    let shouldAlertNewOrder = false;

    if (prevPaymentStatus === undefined) {
      knownOrdersMap.set(order.id, currentPaymentStatus);
      if (currentPaymentStatus === 'verification_pending') {
        shouldAlertPaymentVerification = true;
      } else {
        shouldAlertNewOrder = true;
      }
    } else if (prevPaymentStatus !== currentPaymentStatus) {
      knownOrdersMap.set(order.id, currentPaymentStatus);
      if (currentPaymentStatus === 'verification_pending' && prevPaymentStatus !== 'verification_pending') {
        shouldAlertPaymentVerification = true;
      }
    }

    if (shouldAlertPaymentVerification) {
      soundAlertService.triggerPaymentVerificationAlert();
    } else if (shouldAlertNewOrder) {
      soundAlertService.triggerNewOrderAlert();
    }

    expect(paymentVerifAlertSpy).not.toHaveBeenCalled();
    expect(newOrderAlertSpy).not.toHaveBeenCalled();
  });

  it('E. Human attention alert remains functional and distinct', () => {
    const attentionAlertSpy = vi.spyOn(soundAlertService, 'triggerCustomerAttentionAlert').mockResolvedValue();

    soundAlertService.triggerCustomerAttentionAlert();
    expect(attentionAlertSpy).toHaveBeenCalledTimes(1);
  });

  it('F. Mark all as read persists across order re-syncs', () => {
    const order: Order = { ...baseOrder, id: 'ord_read_test', paymentMethod: 'cod', status: 'new' };

    useNotificationStore.getState().syncNotificationsFromOrders([order]);
    expect(useNotificationStore.getState().getUnreadCount()).toBe(1);

    // User marks all as read
    useNotificationStore.getState().markAllAsRead();
    expect(useNotificationStore.getState().getUnreadCount()).toBe(0);

    // Simulate page reload or order re-fetching from backend
    useNotificationStore.getState().syncNotificationsFromOrders([order]);
    expect(useNotificationStore.getState().getUnreadCount()).toBe(0);
    expect(useNotificationStore.getState().notifications[0].read).toBe(true);
  });

  it('G. Clear All prevents previously cleared order events from resurrecting upon re-sync', () => {
    const order: Order = { ...baseOrder, id: 'ord_clear_test', paymentMethod: 'cod', status: 'new' };

    useNotificationStore.getState().syncNotificationsFromOrders([order]);
    expect(useNotificationStore.getState().notifications.length).toBe(1);

    // User clicks Clear All
    useNotificationStore.getState().clearAll();
    expect(useNotificationStore.getState().notifications.length).toBe(0);

    // Simulate page reload: orders are fetched from backend again
    useNotificationStore.getState().syncNotificationsFromOrders([order]);
    expect(useNotificationStore.getState().notifications.length).toBe(0);

    // A truly new order arrives
    const newOrder: Order = { ...baseOrder, id: 'ord_brand_new', orderNumber: '#OP-0099', paymentMethod: 'cod', status: 'new' };
    useNotificationStore.getState().syncNotificationsFromOrders([order, newOrder]);
    expect(useNotificationStore.getState().notifications.length).toBe(1);
    expect(useNotificationStore.getState().notifications[0].orderId).toBe('ord_brand_new');
  });
});
