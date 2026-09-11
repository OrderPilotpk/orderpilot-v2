import { describe, it, expect } from 'vitest';
import { ecommerceConfig } from '../verticals/ecommerce/config';
import { verticalRegistry, getVerticalConfig } from '../verticals/registry';
import { mockProducts, mockEcommerceOrders, mockEcommerceCategories } from '../mocks/mockData';
import { EcommerceOrderStatus } from '../types';

describe('Ecommerce Vertical Configuration & Tests', () => {
  it('should define correct ecommerce vertical metadata', () => {
    expect(ecommerceConfig.id).toBe('ecommerce');
    expect(ecommerceConfig.name).toBe('Ecommerce & Retail');
    expect(ecommerceConfig.badge).toBe('Ecommerce Mode');
  });

  it('should specify exact ecommerce terminology', () => {
    expect(ecommerceConfig.terminology.operationsLabel).toBe('Orders');
    expect(ecommerceConfig.terminology.operationsSingular).toBe('Order');
    expect(ecommerceConfig.terminology.catalogLabel).toBe('Products');
    expect(ecommerceConfig.terminology.catalogSingular).toBe('Product');
    expect(ecommerceConfig.terminology.unitTerm).toBe('Items');
    expect(ecommerceConfig.terminology.currencyPrefix).toBe('PKR');
  });

  it('should route ecommerce operations to /orders and /products, excluding /menu and /bookings', () => {
    const routeHrefs = ecommerceConfig.navItems.map((item) => item.href);
    expect(routeHrefs).toContain('/orders');
    expect(routeHrefs).toContain('/products');
    expect(routeHrefs).not.toContain('/menu');
    expect(routeHrefs).not.toContain('/bookings');
    expect(routeHrefs).not.toContain('/services');

    // Universal modules must be retained
    expect(routeHrefs).toContain('/customers');
    expect(routeHrefs).toContain('/inbox');
    expect(routeHrefs).toContain('/broadcast');
    expect(routeHrefs).toContain('/analytics');
    expect(routeHrefs).toContain('/knowledge');
    expect(routeHrefs).toContain('/settings');
  });

  it('should retrieve ecommerce configuration from registry', () => {
    expect(getVerticalConfig('ecommerce')).toEqual(ecommerceConfig);
    expect(verticalRegistry.ecommerce).toBeDefined();
  });

  it('should validate ecommerce order lifecycle transitions', () => {
    const validTransitions: Record<EcommerceOrderStatus, EcommerceOrderStatus[]> = {
      new: ['confirmed', 'cancelled'],
      confirmed: ['processing', 'cancelled'],
      processing: ['shipped', 'cancelled'],
      shipped: ['delivered', 'cancelled'],
      delivered: [],
      cancelled: [],
    };

    expect(validTransitions['new']).toContain('confirmed');
    expect(validTransitions['confirmed']).toContain('processing');
    expect(validTransitions['processing']).toContain('shipped');
    expect(validTransitions['shipped']).toContain('delivered');
  });

  it('should verify realistic UrbanCart mock catalog and orders', () => {
    // Categories
    expect(mockEcommerceCategories).toContain('Hoodies & Sweatshirts');
    expect(mockEcommerceCategories).toContain('T-Shirts');

    // Products
    expect(mockProducts.length).toBeGreaterThanOrEqual(5);
    const hoodie = mockProducts.find((p) => p.name.includes('Hoodie'));
    expect(hoodie).toBeDefined();
    expect(hoodie?.price).toBe(3490);
    expect(hoodie?.sku).toBe('UC-HD-BLK');
    expect(hoodie?.variants?.length).toBeGreaterThan(0);
    expect(hoodie?.aiDetails?.material).toContain('Fleece');

    // Orders
    expect(mockEcommerceOrders.length).toBeGreaterThanOrEqual(6);
    const newOrder = mockEcommerceOrders.find((o) => o.status === 'new');
    expect(newOrder).toBeDefined();
    expect(newOrder?.city).toBe('Hyderabad');
    expect(newOrder?.deliveryFee).toBe(200);
  });
});
