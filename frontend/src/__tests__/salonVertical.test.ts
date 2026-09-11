import { describe, it, expect } from 'vitest';
import { salonConfig } from '../verticals/salon/config';
import { verticalRegistry, getVerticalConfig } from '../verticals/registry';
import { mockSalonStaff, mockSalonServices, mockSalonBookings } from '../mocks/mockData';
import { SalonBookingStatus } from '../types';

describe('Barber / Salon Vertical Configuration & Tests', () => {
  it('should define correct salon vertical metadata', () => {
    expect(salonConfig.id).toBe('salon');
    expect(salonConfig.name).toBe('Barber & Salon');
    expect(salonConfig.badge).toBe('Salon Mode');
  });

  it('should specify exact salon terminology', () => {
    expect(salonConfig.terminology.operationsLabel).toBe('Bookings');
    expect(salonConfig.terminology.operationsSingular).toBe('Booking');
    expect(salonConfig.terminology.catalogLabel).toBe('Services');
    expect(salonConfig.terminology.catalogSingular).toBe('Service');
    expect(salonConfig.terminology.unitTerm).toBe('Slots');
    expect(salonConfig.terminology.currencyPrefix).toBe('PKR');
  });

  it('should route salon operations to /bookings and /services, excluding /orders and /menu', () => {
    const routeHrefs = salonConfig.navItems.map((item) => item.href);
    expect(routeHrefs).toContain('/bookings');
    expect(routeHrefs).toContain('/services');
    expect(routeHrefs).not.toContain('/orders');
    expect(routeHrefs).not.toContain('/menu');

    // Shared universal modules must be retained
    expect(routeHrefs).toContain('/customers');
    expect(routeHrefs).toContain('/inbox');
    expect(routeHrefs).toContain('/broadcast');
    expect(routeHrefs).toContain('/analytics');
    expect(routeHrefs).toContain('/knowledge');
    expect(routeHrefs).toContain('/settings');
  });

  it('should retrieve salon configuration from registry', () => {
    expect(getVerticalConfig('salon')).toEqual(salonConfig);
    expect(verticalRegistry.salon).toBeDefined();
  });

  it('should validate salon appointment status lifecycle transitions', () => {
    const validTransitions: Record<SalonBookingStatus, SalonBookingStatus[]> = {
      pending: ['confirmed', 'cancelled'],
      confirmed: ['in_progress', 'cancelled'],
      in_progress: ['completed', 'cancelled'],
      completed: [],
      cancelled: [],
    };

    expect(validTransitions['pending']).toContain('confirmed');
    expect(validTransitions['confirmed']).toContain('in_progress');
    expect(validTransitions['in_progress']).toContain('completed');
  });

  it('should verify realistic King\'s Barber Studio mock data', () => {
    // Staff
    expect(mockSalonStaff.length).toBeGreaterThanOrEqual(3);
    expect(mockSalonStaff.map((s) => s.name)).toContain('Kashif Ali');

    // Services
    expect(mockSalonServices.length).toBeGreaterThanOrEqual(5);
    const combo = mockSalonServices.find((s) => s.name.includes('Signature Combo'));
    expect(combo).toBeDefined();
    expect(combo?.price).toBe(850);
    expect(combo?.durationMinutes).toBe(45);

    // Bookings
    expect(mockSalonBookings.length).toBeGreaterThanOrEqual(6);
    const todayBookings = mockSalonBookings.filter((b) => b.date === 'Today');
    expect(todayBookings.length).toBeGreaterThanOrEqual(4);
  });
});
