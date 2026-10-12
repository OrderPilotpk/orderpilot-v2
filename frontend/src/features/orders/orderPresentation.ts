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

export function paymentMethodLabel(order: Order): string {
  if (order.paymentMethod === 'cod' || order.paymentMethod === 'cash') {
    if (order.fulfillmentType === 'dine_in') return 'Pay at Table';
    if (order.fulfillmentType === 'pickup') return 'Pay at Pickup';
    return 'Cash on Delivery';
  }
  return order.paymentMethod?.replace(/_/g, ' ') || '';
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
