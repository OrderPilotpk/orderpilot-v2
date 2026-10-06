// @vitest-environment jsdom
import { render, screen } from '@testing-library/react';
import { describe, expect, it, vi } from 'vitest';
import { OrdersTable } from '../features/orders/OrdersTable';
import { matchesOrderFilters, matchesOrderSearch } from '../features/orders/orderPresentation';
import type { Order } from '../types';

const orders: Order[] = [
  {
    id: 'web-delivery', orderNumber: '#WEB-1', customerId: 'c1', customerName: 'Web Customer', customerPhone: '03000000001', deliveryAddress: 'Street 1', area: 'Latifabad', status: 'new', items: [], subtotal: 500, deliveryFee: 100, discount: 0, total: 600, paymentMethod: 'cod', paymentStatus: 'pending', createdAt: new Date().toISOString(), updatedAt: new Date().toISOString(), source: 'web', fulfillmentType: 'delivery',
  },
  {
    id: 'qr-dine-in', orderNumber: '#QR-1', customerId: 'c2', customerName: 'QR Customer', customerPhone: '03000000002', deliveryAddress: '', area: '', status: 'new', items: [], subtotal: 500, deliveryFee: 0, discount: 0, total: 500, paymentMethod: 'cash', paymentStatus: 'pending', createdAt: new Date().toISOString(), updatedAt: new Date().toISOString(), source: 'qr_menu', fulfillmentType: 'dine_in', tableNumber: '5',
  },
  {
    id: 'whatsapp-pickup', orderNumber: '#WA-1', customerId: 'c3', customerName: 'WhatsApp Customer', customerPhone: '03000000003', deliveryAddress: '', area: '', status: 'new', items: [], subtotal: 500, deliveryFee: 0, discount: 0, total: 500, paymentMethod: 'cod', paymentStatus: 'pending', createdAt: new Date().toISOString(), updatedAt: new Date().toISOString(), source: 'whatsapp', fulfillmentType: 'pickup',
  },
];

vi.mock('../hooks/useOrders', () => ({
  useOrders: () => ({ orders, isLoading: false, error: null }),
}));
vi.mock('../store/ui.store', () => ({
  useUIStore: () => ({ openOrderDetail: vi.fn() }),
}));
vi.mock('../store/dateFilter.store', () => ({
  useDateFilterStore: () => ({ isDateInFilter: () => true }),
}));

describe('order source and fulfillment presentation', () => {
  it('filters web, QR Menu, WhatsApp, and fulfillment types', () => {
    expect(orders.filter((order) => matchesOrderFilters(order, 'web', 'all')).map((order) => order.id)).toEqual(['web-delivery']);
    expect(orders.filter((order) => matchesOrderFilters(order, 'qr_menu', 'all')).map((order) => order.id)).toEqual(['qr-dine-in']);
    expect(orders.filter((order) => matchesOrderFilters(order, 'whatsapp', 'all')).map((order) => order.id)).toEqual(['whatsapp-pickup']);
    expect(orders.filter((order) => matchesOrderFilters(order, 'all', 'delivery')).map((order) => order.id)).toEqual(['web-delivery']);
    expect(orders.filter((order) => matchesOrderFilters(order, 'all', 'pickup')).map((order) => order.id)).toEqual(['whatsapp-pickup']);
    expect(orders.filter((order) => matchesOrderFilters(order, 'all', 'dine_in')).map((order) => order.id)).toEqual(['qr-dine-in']);
  });

  it('renders distinct origin/order type and contextual COD wording in the table', () => {
    render(<OrdersTable />);

    expect(screen.getByText('Web Storefront')).toBeTruthy();
    expect(screen.getByText('Delivery')).toBeTruthy();
    expect(screen.getByText('QR Menu')).toBeTruthy();
    expect(screen.getByText('Dine-In • Table 5')).toBeTruthy();
    expect(screen.getByText('WhatsApp')).toBeTruthy();
    expect(screen.getByText('Pickup')).toBeTruthy();
    expect(screen.getByText('Cash on Delivery')).toBeTruthy();
    expect(screen.getByText('Pay at Table')).toBeTruthy();
    expect(screen.getByText('Pay at Pickup')).toBeTruthy();
  });

  it('searches source label, fulfillment, and table number', () => {
    expect(orders.filter((order) => matchesOrderSearch(order, 'web storefront')).map((order) => order.id)).toEqual(['web-delivery']);
    expect(orders.filter((order) => matchesOrderSearch(order, 'pickup')).map((order) => order.id)).toEqual(['whatsapp-pickup']);
    expect(orders.filter((order) => matchesOrderSearch(order, 'table 5')).map((order) => order.id)).toEqual(['qr-dine-in']);
  });
});
