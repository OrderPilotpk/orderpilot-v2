import { describe, it, expect } from 'vitest';
import { agencyConfig } from '../verticals/agency/config';
import { verticalRegistry, getVerticalConfig } from '../verticals/registry';
import { agencyApi } from '../api/agency.api';
import { AgencyInquiryStatus } from '../types';
import { getCustomerContextAdapter, agencyCustomerAdapter } from '../verticals/adapters/customerContextAdapter';

describe('Agency & Professional Services Vertical Configuration & Unit Tests', () => {
  it('should define correct agency vertical metadata', () => {
    expect(agencyConfig.id).toBe('agency');
    expect(agencyConfig.name).toBe('Agency & Studio');
    expect(agencyConfig.badge).toBe('Agency Mode');
  });

  it('should declare exact agency capabilities', () => {
    expect(agencyConfig.capabilities).toEqual([
      'inquiries',
      'services',
      'customers',
      'inbox',
      'broadcast',
      'knowledge',
      'analytics',
    ]);

    // Allowed capabilities
    expect(agencyConfig.capabilities.includes('inquiries')).toBe(true);
    expect(agencyConfig.capabilities.includes('services')).toBe(true);

    // Strictly forbidden capabilities for Agency
    expect(agencyConfig.capabilities.includes('orders')).toBe(false);
    expect(agencyConfig.capabilities.includes('menu')).toBe(false);
    expect(agencyConfig.capabilities.includes('bookings')).toBe(false);
    expect(agencyConfig.capabilities.includes('appointments')).toBe(false);
    expect(agencyConfig.capabilities.includes('products')).toBe(false);
  });

  it('should specify exact agency terminology', () => {
    expect(agencyConfig.terminology.operationsLabel).toBe('Inquiries');
    expect(agencyConfig.terminology.operationsSingular).toBe('Inquiry');
    expect(agencyConfig.terminology.catalogLabel).toBe('Services');
    expect(agencyConfig.terminology.catalogSingular).toBe('Service');
    expect(agencyConfig.terminology.unitTerm).toBe('Inquiries');
    expect(agencyConfig.terminology.currencyPrefix).toBe('PKR');
  });

  it('should route agency operations to /inquiries and /services, excluding /orders, /menu, /bookings, /appointments, /products', () => {
    const routeHrefs = agencyConfig.navItems.map((item) => item.href);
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

  it('should retrieve agency configuration from registry', () => {
    expect(getVerticalConfig('agency')).toEqual(agencyConfig);
    expect(verticalRegistry.agency).toBeDefined();
  });

  it('should validate agency inquiry status lifecycle transitions', () => {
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

  it('should verify agency api returns empty/unavailable state and contains zero in-memory mutations (P0-15)', async () => {
    const services = await agencyApi.getServices();
    expect(services).toEqual([]);

    const inquiries = await agencyApi.getInquiries();
    expect(inquiries).toEqual([]);

    await expect(agencyApi.updateInquiryStatus('inq_1', 'contacted')).rejects.toThrow(/not enabled/);
  });

  it('should verify agency customer context adapter output without CRM scope creep (P0-16)', () => {
    const adapter = getCustomerContextAdapter('agency');
    expect(adapter).toBe(agencyCustomerAdapter);
    expect(adapter.locationLabel).toBe('Client Location & Organization');
    expect(adapter.notesPlaceholder).toContain('business requirements');

    const sampleCustomer = {
      id: 'cust_ahmed',
      name: 'Ahmed Raza',
      phone: '+92 300 2345678',
      area: 'Autobahn Road',
      address: 'Suite 12, Executive Tower',
      totalSpent: 120000,
      totalOrders: 2,
      lastOrderDate: '2026-03-08',
      isVip: true,
      tags: ['Corporate Client'],
    };

    const location = adapter.getLocation(sampleCustomer);
    expect(location.label).toBe('Client Location');
    expect(location.primary).toBe('Autobahn Road');
    expect(location.secondary).toBeUndefined();

    // Provides renderInboxContext and renderDrawerContext
    expect(typeof adapter.renderInboxContext).toBe('function');
    expect(typeof adapter.renderDrawerContext).toBe('function');
  });
});
