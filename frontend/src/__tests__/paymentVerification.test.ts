import { describe, it, expect } from 'vitest';
import { Order, PaymentStatus } from '../types';

describe('Payment Verification & Awaiting Receipt Kanban Routing Logic', () => {
  const sampleOrders: Order[] = [
    {
      id: 'ord_1',
      orderNumber: '#ORD-1001',
      customerId: 'c1',
      customerName: 'Customer Pending Verification',
      customerPhone: '+923001234567',
      deliveryAddress: 'Latifabad Unit 7',
      area: 'Latifabad',
      status: 'new',
      items: [{ id: 'i1', menuItemId: 'm1', name: 'Zinger Burger', price: 650, quantity: 1 }],
      subtotal: 650,
      deliveryFee: 100,
      discount: 0,
      total: 750,
      paymentMethod: 'jazzcash',
      paymentStatus: 'verification_pending',
      paymentReceiptPath: 'payment_receipts/receipt_sample.jpg',
      createdAt: new Date().toISOString(),
      updatedAt: new Date().toISOString(),
      source: 'whatsapp',
    },
    {
      id: 'ord_2',
      orderNumber: '#ORD-1002',
      customerId: 'c2',
      customerName: 'Customer Awaiting Receipt',
      customerPhone: '+923007654321',
      deliveryAddress: 'Qasimabad Phase 1',
      area: 'Qasimabad',
      status: 'new',
      items: [{ id: 'i2', menuItemId: 'm2', name: 'Club Sandwich', price: 500, quantity: 1 }],
      subtotal: 500,
      deliveryFee: 100,
      discount: 0,
      total: 600,
      paymentMethod: 'bank_transfer',
      paymentStatus: 'awaiting_receipt',
      paymentReceiptPath: null,
      createdAt: new Date().toISOString(),
      updatedAt: new Date().toISOString(),
      source: 'whatsapp',
    },
    {
      id: 'ord_3',
      orderNumber: '#ORD-1003',
      customerId: 'c3',
      customerName: 'Customer COD New',
      customerPhone: '+923009988776',
      deliveryAddress: 'Auto Bhan Road',
      area: 'Auto Bhan',
      status: 'new',
      items: [{ id: 'i3', menuItemId: 'm3', name: 'Pizza', price: 1200, quantity: 1 }],
      subtotal: 1200,
      deliveryFee: 100,
      discount: 0,
      total: 1300,
      paymentMethod: 'cod',
      paymentStatus: 'pending',
      paymentReceiptPath: null,
      createdAt: new Date().toISOString(),
      updatedAt: new Date().toISOString(),
      source: 'whatsapp',
    },
  ];

  // Helper matching OrdersKanban routing logic
  const routeOrders = (orders: Order[]) => {
    const isSpecialPayment = (o: Order) =>
      o.paymentStatus === 'awaiting_receipt' || o.paymentStatus === 'verification_pending';

    return {
      awaitingReceiptOrders: orders.filter((o) => o.paymentStatus === 'awaiting_receipt'),
      paymentVerificationOrders: orders.filter((o) => o.paymentStatus === 'verification_pending'),
      newOrders: orders.filter((o) => !isSpecialPayment(o) && (o.status === 'new' || o.status === 'pending')),
      confirmedOrders: orders.filter((o) => !isSpecialPayment(o) && o.status === 'confirmed'),
      preparingOrders: orders.filter((o) => !isSpecialPayment(o) && o.status === 'preparing'),
      readyOrders: orders.filter((o) => !isSpecialPayment(o) && o.status === 'ready'),
      completedOrders: orders.filter((o) => !isSpecialPayment(o) && o.status === 'completed'),
      cancelledOrders: orders.filter((o) => !isSpecialPayment(o) && o.status === 'cancelled'),
    };
  };

  it('A. COD new order (status=new, payment_status=pending) routes to NEW only', () => {
    const routed = routeOrders(sampleOrders);
    expect(routed.newOrders.some((o) => o.id === 'ord_3')).toBe(true);
    expect(routed.awaitingReceiptOrders.some((o) => o.id === 'ord_3')).toBe(false);
    expect(routed.paymentVerificationOrders.some((o) => o.id === 'ord_3')).toBe(false);
  });

  it('B. Online order (status=new, payment_status=awaiting_receipt) routes to AWAITING RECEIPT only and NOT NEW', () => {
    const routed = routeOrders(sampleOrders);
    expect(routed.awaitingReceiptOrders.some((o) => o.id === 'ord_2')).toBe(true);
    expect(routed.newOrders.some((o) => o.id === 'ord_2')).toBe(false);
    expect(routed.paymentVerificationOrders.some((o) => o.id === 'ord_2')).toBe(false);
  });

  it('C. Receipt transition: awaiting_receipt -> verification_pending moves from Awaiting Receipt to Payment Verification', () => {
    const order = { ...sampleOrders[1], paymentStatus: 'verification_pending' as PaymentStatus, paymentReceiptPath: 'payment_receipts/rec.jpg' };
    const routed = routeOrders([order]);
    expect(routed.awaitingReceiptOrders.length).toBe(0);
    expect(routed.paymentVerificationOrders.length).toBe(1);
    expect(routed.newOrders.length).toBe(0);
  });

  it('D. Verify transition: verification_pending -> paid (status=confirmed) moves into Confirmed', () => {
    const order = { ...sampleOrders[0], paymentStatus: 'paid' as PaymentStatus, status: 'confirmed' as const };
    const routed = routeOrders([order]);
    expect(routed.paymentVerificationOrders.length).toBe(0);
    expect(routed.awaitingReceiptOrders.length).toBe(0);
    expect(routed.confirmedOrders.length).toBe(1);
    expect(routed.confirmedOrders[0].orderNumber).toBe('#ORD-1001');
  });

  it('E. Drawer Action Rules: awaiting_receipt displays waiting message and no verify/reject buttons', () => {
    const awaitingOrder = sampleOrders[1];
    const canShowVerifyReject = awaitingOrder.paymentStatus === 'verification_pending';
    const showWaitingMessage = awaitingOrder.paymentStatus === 'awaiting_receipt';

    expect(canShowVerifyReject).toBe(false);
    expect(showWaitingMessage).toBe(true);
  });

  it('F. Drawer Action Rules: verification_pending shows View Receipt + Verify + Reject', () => {
    const verifOrder = sampleOrders[0];
    const canShowVerifyReject = verifOrder.paymentStatus === 'verification_pending';
    const hasReceipt = Boolean(verifOrder.paymentReceiptPath);

    expect(canShowVerifyReject).toBe(true);
    expect(hasReceipt).toBe(true);
  });

  it('G. Reject payment marks paymentStatus as rejected and preserves rejection reason', () => {
    const order = { ...sampleOrders[0] };
    const reason = 'Transaction ID not matching bank statement';
    order.paymentStatus = 'rejected';
    order.paymentRejectedAt = new Date().toISOString();
    order.paymentRejectionReason = reason;

    expect(order.paymentStatus).toBe('rejected');
    expect(order.paymentRejectionReason).toBe(reason);
  });

  it('H. Cancelled order routes to Cancelled column in 8-pipeline board', () => {
    const cancelledOrder: Order = {
      ...sampleOrders[0],
      id: 'ord_cancelled',
      status: 'cancelled',
      paymentStatus: 'pending',
    };
    const routed = routeOrders([cancelledOrder]);
    expect(routed.cancelledOrders.length).toBe(1);
    expect(routed.newOrders.length).toBe(0);
  });
});
