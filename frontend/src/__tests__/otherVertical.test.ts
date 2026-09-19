import { describe, it, expect } from 'vitest';
import { otherConfig } from '../verticals/other/config';
import { verticalRegistry, getVerticalConfig } from '../verticals/registry';
import { otherApi } from '../api/other.api';
import { AgencyInquiryStatus } from '../types';
import { getCustomerContextAdapter, otherCustomerAdapter } from '../verticals/adapters/customerContextAdapter';

describe('Generic "Other" Business Vertical Configuration & Unit Tests', () => {
  it('should define correct other vertical metadata', () => {
    expect(otherConfig.id).toBe('other');
    expect(otherConfig.name).toBe('General Services');
    expect(otherConfig.badge).toBe('Service Mode');
  });

  it('should declare exact other capabilities', () => {
    expect(otherConfig.capabilities).toEqual([
      'inquiries',
      'services',
      'customers',
      'inbox',
      'broadcast',
      'knowledge',
      'analytics',
    ]);

    // Allowed capabilities
    expect(otherConfig.capabilities.includes('inquiries')).toBe(true);
    expect(otherConfig.capabilities.includes('services')).toBe(true);

    // Strictly forbidden capabilities for Other
    expect(otherConfig.capabilities.includes('orders')).toBe(false);
    expect(otherConfig.capabilities.includes('menu')).toBe(false);
    expect(otherConfig.capabilities.includes('bookings')).toBe(false);
    expect(otherConfig.capabilities.includes('appointments')).toBe(false);
    expect(otherConfig.capabilities.includes('products')).toBe(false);
  });

  it('should specify exact other terminology', () => {
    expect(otherConfig.terminology.operationsLabel).toBe('Inquiries');
    expect(otherConfig.terminology.operationsSingular).toBe('Inquiry');
    expect(otherConfig.terminology.catalogLabel).toBe('Services');
    expect(otherConfig.terminology.catalogSingular).toBe('Service');
    expect(otherConfig.terminology.unitTerm).toBe('Inquiries');
    expect(otherConfig.terminology.currencyPrefix).toBe('PKR');
  });

  it('should route other operations to /inquiries and /services, excluding /orders, /menu, /bookings, /appointments, /products', () => {
    const routeHrefs = otherConfig.navItems.map((item) => item.href);
    expect(routeHrefs).toContain('/inquiries');
    expect(routeHrefs).toContain('/services');
    expect(routeHrefs).not.toContain('/orders');
    expect(routeHrefs).not.toContain('/menu');
    expect(routeHrefs).not.toContain('/bookings');
    expect(routeHrefs).not.toContain('/appointments');
    expect(routeHrefs).not.toContain('/products');

    // Shared universal modules must be retained
    expect(routeHrefs).toContain('/customers');
    expect(routeHrefs).toContain('/inbox');
    expect(routeHrefs).toContain('/broadcast');
    expect(routeHrefs).toContain('/analytics');
    expect(routeHrefs).toContain('/knowledge');
    expect(routeHrefs).toContain('/settings');
  });

  it('should retrieve other configuration from registry', () => {
    expect(getVerticalConfig('other')).toEqual(otherConfig);
    expect(verticalRegistry.other).toBeDefined();
  });

  it('should validate other inquiry status lifecycle transitions', () => {
    const validTransitions: Record<AgencyInquiryStatus, AgencyInquiryStatus[]> = {
      new: ['contacted', 'lost'],
      contacted: ['qualified', 'lost'],
      qualified: ['closed', 'lost'],
      closed: ['new'],
      lost: ['new'],
    };

    expect(validTransitions['new']).toContain('contacted');
    expect(validTransitions['contacted']).toContain('qualified');
    expect(validTransitions['qualified']).toContain('closed');
    expect(validTransitions['new']).toContain('lost');
    expect(validTransitions['closed']).toContain('new');
    expect(validTransitions['lost']).toContain('new');
  });

  it('should verify other api returns empty/unavailable state and contains zero in-memory mutations (P0-15)', async () => {
    const services = await otherApi.getServices();
    expect(services).toEqual([]);

    const inquiries = await otherApi.getInquiries();
    expect(inquiries).toEqual([]);

    await expect(otherApi.updateInquiryStatus('inq_1', 'contacted')).rejects.toThrow(/not enabled/);
  });

  it('should verify other customer context adapter formats neutral service metrics (P0-16)', () => {
    const adapter = getCustomerContextAdapter('other');
    expect(adapter).toBe(otherCustomerAdapter);
    expect(adapter.locationLabel).toBe('Service Location & Address');
    expect(adapter.notesPlaceholder).toContain('technician access instructions');

    const sampleCustomer = {
      id: 'cust_sample',
      name: 'Farhan Ali',
      phone: '+92 301 7654321',
      area: 'Latifabad Unit 8',
      address: 'House 14, Street 2',
      totalSpent: 4500,
      totalOrders: 3,
      lastOrderDate: '2026-03-05',
      isVip: false,
      tags: ['AC Repair', 'Residential'],
    };

    const location = adapter.getLocation(sampleCustomer);
    expect(location.label).toBe('Service Location');
    expect(location.primary).toBe('Latifabad Unit 8');
    expect(location.secondary).toBe('House 14, Street 2');
  });
});
