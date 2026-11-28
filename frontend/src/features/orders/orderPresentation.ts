import { Order } from '../../types';

export type OrderSourceFilter = 'all' | 'web' | 'qr_menu' | 'whatsapp' | 'manual';
export type FulfillmentFilter = 'all' | 'delivery' | 'pickup' | 'dine_in';
export type PaymentQuickView = 'awaiting_receipt' | 'verification_pending' | 'rejected' | 'failed';
export type QuickView = 'all' | PaymentQuickView | 'cancelled';

export function orderSourceLabel(source?: string): 'QR Menu' | 'Web Storefront' | 'WhatsApp' | 'Manual' {
  if (source === 'qr_menu') return 'QR Menu';
  if (source === 'web') return 'Web Storefront';
  if (source === 'manual') return 'Manual';
  return 'WhatsApp';
}

export function fulfillmentLabel(fulfillmentType?: Order['fulfillmentType']): 'Delivery' | 'Pickup' | 'Dine-In' {
  if (fulfillmentType === 'pickup') return 'Pickup';
  if (fulfillmentType === 'dine_in') return 'Dine-In';
  return 'Delivery';
}

export function orderTypeContext(order: Order): string {
  if (order.fulfillmentType === 'dine_in') {
    return order.tableNumber ? `Dine-In • Table ${order.tableNumber}` : 'Dine-In';
  }
  if (order.fulfillmentType === 'pickup') return 'Pickup';
  return 'Delivery';
}

/** The proper names of the online payment methods. Anything else is shown as plain words with a capital first letter. */
const ONLINE_METHOD_NAMES: Record<string, string> = { jazzcash: 'JazzCash', easypaisa: 'EasyPaisa', bank_transfer: 'Bank transfer', raast: 'Raast' };

export function onlineMethodName(method: string | null | undefined): string {
  const key = String(method || '').trim().toLowerCase();
  if (!key) return '';
  if (ONLINE_METHOD_NAMES[key]) return ONLINE_METHOD_NAMES[key];
  const words = key.replace(/_/g, ' ');
  return words.charAt(0).toUpperCase() + words.slice(1);
}

export function paymentMethodLabel(order: Order): string {
  if (order.paymentMethod === 'cod' || order.paymentMethod === 'cash') {
    if (order.fulfillmentType === 'dine_in') return 'Pay at Table';
    if (order.fulfillmentType === 'pickup') return 'Pay at Pickup';
    return 'Cash on Delivery';
  }
  return onlineMethodName(order.paymentMethod);
}

export function matchesOrderSearch(order: Order, searchQuery: string): boolean {
  const query = searchQuery.trim().toLowerCase();
  if (!query) return true;
  return [
    order.orderNumber,
    order.customerName,
    order.customerPhone,
    order.area,
    order.tableNumber,
    order.tableNumber ? `Table ${order.tableNumber}` : undefined,
    orderSourceLabel(order.source),
    fulfillmentLabel(order.fulfillmentType),
    order.fulfillmentType?.replace('_', ' '),
  ].some((value) => value?.toLowerCase().includes(query));
}

export function matchesOrderFilters(
  order: Order,
  sourceFilter: OrderSourceFilter,
  fulfillmentFilter: FulfillmentFilter,
): boolean {
  return (
    (sourceFilter === 'all' || order.source === sourceFilter) &&
    (fulfillmentFilter === 'all' || order.fulfillmentType === fulfillmentFilter)
  );
}

/** Returns the exact focused-view membership from an already context-filtered order set. */
export function getQuickViewOrders(orders: Order[], quickView: Exclude<QuickView, 'all'>): Order[] {
  if (quickView === 'cancelled') {
    return orders.filter((order) => order.status === 'cancelled');
  }

  return orders.filter((order) => order.status !== 'cancelled' && order.paymentStatus === quickView);
}

/** True for an online-payment order (JazzCash, EasyPaisa, bank transfer) placed on the web menu, where the customer sends a screenshot. */
export function isWebScreenshotOrder(order: Partial<Order>): boolean {
  return order.source === 'web' && order.paymentMethod !== 'cod' && order.paymentMethod !== 'cash' && !!order.paymentMethod;
}

export interface PaymentStateNote {
  title: string;
  detail: string;
}

/** Plain-English explanation of a payment that is holding an order, with what staff can do next. WhatsApp and web menu orders share one flow. */
export function paymentStateNote(order: Partial<Order>): PaymentStateNote | null {
  const web = isWebScreenshotOrder(order);
  const proof = web ? 'screenshot' : 'receipt';
  switch (order.paymentStatus) {
    case 'awaiting_receipt':
      return web
        ? { title: 'Waiting for payment screenshot', detail: 'The customer has not sent their payment screenshot yet. You can only confirm this order after you have checked the screenshot.' }
        : { title: 'Waiting for receipt', detail: 'The customer has not sent their payment receipt yet. You can only confirm this order after you have checked the receipt.' };
    case 'verification_pending':
      return { title: web ? 'Screenshot received: verify' : 'Receipt received: verify', detail: `Open the ${proof} and check the amount and account. Press Verify Payment if it is correct, or Reject Payment if it is not.` };
    case 'rejected':
      return web
        ? { title: 'Payment rejected: waiting for a new screenshot', detail: 'The customer can send a new screenshot. You can confirm this order once it has been checked.' }
        : { title: 'Payment rejected', detail: 'This payment was rejected. The order cannot move forward until a new receipt is verified.' };
    default:
      return null;
  }
}
