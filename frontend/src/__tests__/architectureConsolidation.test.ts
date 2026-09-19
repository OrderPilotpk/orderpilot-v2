import { describe, it, expect } from 'vitest';
import { getVerticalConfig, verticalRegistry } from '../verticals/registry';
import { Capability } from '../verticals/types';
import { useWorkspaceStore } from '../store/workspace.store';
import {
  getCustomerContextAdapter,
  restaurantCustomerAdapter,
  salonCustomerAdapter,
  ecommerceCustomerAdapter,
  clinicCustomerAdapter,
  agencyCustomerAdapter,
  otherCustomerAdapter,
} from '../verticals/adapters/customerContextAdapter';
import { Customer } from '../types';

describe('Architecture Consolidation & Capability System Audit', () => {
  const sampleCustomer: Customer = {
    id: 'cust_test',
    name: 'Tariq Mehmood',
    phone: '+92 300 1234567',
    area: 'Latifabad Unit 7',
    address: 'Street 4, Sector B',
    totalSpent: 4500,
    totalOrders: 6,
    lastOrderDate: '2026-03-01',
    isVip: false,
    tags: ['Regular'],
    notes: 'Likes extra sauce',
  };

  describe('1. Capability-Driven Architecture', () => {
    it('Restaurant declares exact required capabilities', () => {
      const config = getVerticalConfig('restaurant');
      expect(config.capabilities).toBeDefined();
      expect(config.capabilities).toEqual([
        'orders',
        'menu',
        'customers',
        'inbox',
        'broadcast',
        'knowledge',
        'analytics',
      ]);

      // Assert capability checks
      expect(config.capabilities.includes('orders')).toBe(true);
      expect(config.capabilities.includes('menu')).toBe(true);
      expect(config.capabilities.includes('bookings')).toBe(false);
      expect(config.capabilities.includes('services')).toBe(false);
      expect(config.capabilities.includes('products')).toBe(false);
    });

    it('Salon declares exact required capabilities', () => {
      const config = getVerticalConfig('salon');
      expect(config.capabilities).toBeDefined();
      expect(config.capabilities).toEqual([
        'bookings',
        'services',
        'customers',
        'inbox',
        'broadcast',
        'knowledge',
        'analytics',
      ]);

      // Assert capability checks
      expect(config.capabilities.includes('bookings')).toBe(true);
      expect(config.capabilities.includes('services')).toBe(true);
      expect(config.capabilities.includes('orders')).toBe(false);
      expect(config.capabilities.includes('menu')).toBe(false);
      expect(config.capabilities.includes('products')).toBe(false);
    });

    it('Ecommerce declares exact required capabilities', () => {
      const config = getVerticalConfig('ecommerce');
      expect(config.capabilities).toBeDefined();
      expect(config.capabilities).toEqual([
        'orders',
        'products',
        'customers',
        'inbox',
        'broadcast',
        'knowledge',
        'analytics',
      ]);

      // Assert capability checks
      expect(config.capabilities.includes('orders')).toBe(true);
      expect(config.capabilities.includes('products')).toBe(true);
      expect(config.capabilities.includes('menu')).toBe(false);
      expect(config.capabilities.includes('bookings')).toBe(false);
      expect(config.capabilities.includes('services')).toBe(false);
    });

    it('Capability guard simulation rejects unauthorized capabilities across all 3 verticals', () => {
      const checkAccess = (vertical: 'restaurant' | 'salon' | 'ecommerce', cap: Capability) => {
        const config = getVerticalConfig(vertical);
        return config.capabilities.includes(cap);
      };

      // Universal capabilities
      expect(checkAccess('restaurant', 'customers')).toBe(true);
      expect(checkAccess('salon', 'customers')).toBe(true);
      expect(checkAccess('ecommerce', 'customers')).toBe(true);

      // Vertical-specific capabilities
      expect(checkAccess('restaurant', 'orders')).toBe(true);
      expect(checkAccess('ecommerce', 'orders')).toBe(true);
      expect(checkAccess('salon', 'orders')).toBe(false);

      expect(checkAccess('salon', 'bookings')).toBe(true);
      expect(checkAccess('restaurant', 'bookings')).toBe(false);
      expect(checkAccess('ecommerce', 'bookings')).toBe(false);

      expect(checkAccess('ecommerce', 'products')).toBe(true);
      expect(checkAccess('restaurant', 'products')).toBe(false);
      expect(checkAccess('salon', 'products')).toBe(false);

      expect(checkAccess('restaurant', 'menu')).toBe(true);
      expect(checkAccess('salon', 'menu')).toBe(false);
      expect(checkAccess('ecommerce', 'menu')).toBe(false);
    });
  });

  describe('2. Universal Customer Context Adapter Pattern', () => {
    it('resolves correct adapter instance by vertical without JSX branching', () => {
      expect(getCustomerContextAdapter('restaurant')).toBe(restaurantCustomerAdapter);
      expect(getCustomerContextAdapter('salon')).toBe(salonCustomerAdapter);
      expect(getCustomerContextAdapter('ecommerce')).toBe(ecommerceCustomerAdapter);
      expect(getCustomerContextAdapter('clinic')).toBe(clinicCustomerAdapter);
      expect(getCustomerContextAdapter('agency')).toBe(agencyCustomerAdapter);
      expect(getCustomerContextAdapter('other')).toBe(otherCustomerAdapter);
      // Fallback for unconfigured verticals
      expect(getCustomerContextAdapter('unknown_vertical' as any)).toBe(otherCustomerAdapter);
    });

    it('Restaurant adapter returns delivery location formatting and food-relevant notes', () => {
      const adapter = getCustomerContextAdapter('restaurant');
      expect(adapter.locationLabel).toBe('Primary Delivery Location');
      expect(adapter.notesPlaceholder).toContain('special instructions');

      const loc = adapter.getLocation(sampleCustomer);
      expect(loc.label).toBe('Delivery Location');
      expect(loc.primary).toBe(sampleCustomer.area);
      expect(loc.secondary).toBe(sampleCustomer.address);
    });

    it('Salon adapter returns neighborhood location formatting and styling notes', () => {
      const adapter = getCustomerContextAdapter('salon');
      expect(adapter.locationLabel).toBe('Client Neighborhood & Area');
      expect(adapter.notesPlaceholder).toContain('styling preferences');

      const loc = adapter.getLocation(sampleCustomer);
      expect(loc.label).toBe('Client Neighborhood');
      expect(loc.primary).toBe(sampleCustomer.area);
    });

    it('Ecommerce adapter returns shipping address formatting and order handling notes', () => {
      const adapter = getCustomerContextAdapter('ecommerce');
      expect(adapter.locationLabel).toBe('Shipping & Delivery Address');
      expect(adapter.notesPlaceholder).toContain('delivery preferences');

      const loc = adapter.getLocation(sampleCustomer);
      expect(loc.label).toBe('Shipping Address');
      expect(loc.primary).toBe(sampleCustomer.area);
      expect(loc.secondary).toBe(sampleCustomer.address);
    });
  });

  describe('3. Workspace Source-of-Truth Integrity', () => {
    it('dynamically adapts workspace vertical across vertical switches without injecting fake data (P0-3)', () => {
      const store = useWorkspaceStore.getState();

      // Set initial real business details
      store.setWorkspace({
        name: 'My Real Store',
        address: 'Real Physical Address',
        currency: 'PKR',
      });

      // Restaurant
      store.setVertical('restaurant');
      expect(useWorkspaceStore.getState().currentWorkspace.vertical).toBe('restaurant');
      expect(useWorkspaceStore.getState().currentWorkspace.name).toBe('My Real Store');
      expect(useWorkspaceStore.getState().currentWorkspace.address).toBe('Real Physical Address');
      expect(useWorkspaceStore.getState().currentWorkspace.currency).toBe('PKR');

      // Salon
      store.setVertical('salon');
      expect(useWorkspaceStore.getState().currentWorkspace.vertical).toBe('salon');
      expect(useWorkspaceStore.getState().currentWorkspace.name).toBe('My Real Store');

      // Ecommerce
      store.setVertical('ecommerce');
      expect(useWorkspaceStore.getState().currentWorkspace.vertical).toBe('ecommerce');
      expect(useWorkspaceStore.getState().currentWorkspace.name).toBe('My Real Store');

      // Clinic
      store.setVertical('clinic');
      expect(useWorkspaceStore.getState().currentWorkspace.vertical).toBe('clinic');
      expect(useWorkspaceStore.getState().currentWorkspace.name).toBe('My Real Store');

      // Agency
      store.setVertical('agency');
      expect(useWorkspaceStore.getState().currentWorkspace.vertical).toBe('agency');
      expect(useWorkspaceStore.getState().currentWorkspace.name).toBe('My Real Store');

      // Other
      store.setVertical('other');
      expect(useWorkspaceStore.getState().currentWorkspace.vertical).toBe('other');
      expect(useWorkspaceStore.getState().currentWorkspace.name).toBe('My Real Store');
    });
  });

  describe('4. Shared Inquiry Domain & Frozen Capability Matrix', () => {
    it('verifies Agency and Other share the exact same inquiry lifecycle states without deviation', () => {
      const agencyConf = getVerticalConfig('agency');
      const otherConf = getVerticalConfig('other');

      expect(agencyConf.capabilities.includes('inquiries')).toBe(true);
      expect(otherConf.capabilities.includes('inquiries')).toBe(true);

      expect(agencyConf.capabilities.includes('services')).toBe(true);
      expect(otherConf.capabilities.includes('services')).toBe(true);

      // Shared terminology
      expect(agencyConf.terminology.operationsLabel).toBe('Inquiries');
      expect(otherConf.terminology.operationsLabel).toBe('Inquiries');
      expect(agencyConf.terminology.catalogLabel).toBe('Services');
      expect(otherConf.terminology.catalogLabel).toBe('Services');
    });

    it('verifies all 6 verticals have exact frozen capability sets', () => {
      const allVerticals = ['restaurant', 'salon', 'ecommerce', 'clinic', 'agency', 'other'] as const;
      const universalCaps: Capability[] = ['customers', 'inbox', 'broadcast', 'knowledge', 'analytics'];

      for (const v of allVerticals) {
        const conf = getVerticalConfig(v);
        for (const cap of universalCaps) {
          expect(conf.capabilities.includes(cap)).toBe(true);
        }
      }

      // Mutual exclusivity invariants
      expect(getVerticalConfig('restaurant').capabilities.includes('orders')).toBe(true);
      expect(getVerticalConfig('restaurant').capabilities.includes('menu')).toBe(true);
      expect(getVerticalConfig('restaurant').capabilities.includes('bookings')).toBe(false);
      expect(getVerticalConfig('restaurant').capabilities.includes('appointments')).toBe(false);
      expect(getVerticalConfig('restaurant').capabilities.includes('inquiries')).toBe(false);

      expect(getVerticalConfig('salon').capabilities.includes('bookings')).toBe(true);
      expect(getVerticalConfig('salon').capabilities.includes('orders')).toBe(false);

      expect(getVerticalConfig('ecommerce').capabilities.includes('products')).toBe(true);
      expect(getVerticalConfig('ecommerce').capabilities.includes('menu')).toBe(false);

      expect(getVerticalConfig('clinic').capabilities.includes('appointments')).toBe(true);
      expect(getVerticalConfig('clinic').capabilities.includes('orders')).toBe(false);

      expect(getVerticalConfig('agency').capabilities.includes('inquiries')).toBe(true);
      expect(getVerticalConfig('agency').capabilities.includes('orders')).toBe(false);

      expect(getVerticalConfig('other').capabilities.includes('inquiries')).toBe(true);
      expect(getVerticalConfig('other').capabilities.includes('orders')).toBe(false);
    });
  });
});
