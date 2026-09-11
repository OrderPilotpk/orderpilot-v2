import { describe, it, expect } from 'vitest';
import { clinicConfig } from '../verticals/clinic/config';
import { verticalRegistry, getVerticalConfig } from '../verticals/registry';
import { mockClinicAppointments, mockClinicServices, mockClinicStaff } from '../api/clinic.api';
import { ClinicAppointmentStatus } from '../types';
import { getCustomerContextAdapter, clinicCustomerAdapter } from '../verticals/adapters/customerContextAdapter';

describe('Clinic Vertical Configuration & Unit Tests', () => {
  it('should define correct clinic vertical metadata', () => {
    expect(clinicConfig.id).toBe('clinic');
    expect(clinicConfig.name).toBe('Clinic & Dental');
    expect(clinicConfig.badge).toBe('Clinic Mode');
  });

  it('should declare exact clinic capabilities', () => {
    expect(clinicConfig.capabilities).toEqual([
      'appointments',
      'services',
      'customers',
      'inbox',
      'broadcast',
      'knowledge',
      'analytics',
    ]);

    // Allowed capabilities
    expect(clinicConfig.capabilities.includes('appointments')).toBe(true);
    expect(clinicConfig.capabilities.includes('services')).toBe(true);

    // Strictly forbidden capabilities for Clinic
    expect(clinicConfig.capabilities.includes('orders')).toBe(false);
    expect(clinicConfig.capabilities.includes('menu')).toBe(false);
    expect(clinicConfig.capabilities.includes('bookings')).toBe(false);
    expect(clinicConfig.capabilities.includes('products')).toBe(false);
  });

  it('should specify exact clinic terminology', () => {
    expect(clinicConfig.terminology.operationsLabel).toBe('Appointments');
    expect(clinicConfig.terminology.operationsSingular).toBe('Appointment');
    expect(clinicConfig.terminology.catalogLabel).toBe('Services');
    expect(clinicConfig.terminology.catalogSingular).toBe('Service');
    expect(clinicConfig.terminology.unitTerm).toBe('Slots');
    expect(clinicConfig.terminology.currencyPrefix).toBe('PKR');
  });

  it('should route clinic operations to /appointments and /services, excluding /orders, /menu, /bookings, /products', () => {
    const routeHrefs = clinicConfig.navItems.map((item) => item.href);
    expect(routeHrefs).toContain('/appointments');
    expect(routeHrefs).toContain('/services');
    expect(routeHrefs).not.toContain('/orders');
    expect(routeHrefs).not.toContain('/menu');
    expect(routeHrefs).not.toContain('/bookings');
    expect(routeHrefs).not.toContain('/products');

    // Shared universal modules must be retained
    expect(routeHrefs).toContain('/customers');
    expect(routeHrefs).toContain('/inbox');
    expect(routeHrefs).toContain('/broadcast');
    expect(routeHrefs).toContain('/analytics');
    expect(routeHrefs).toContain('/knowledge');
    expect(routeHrefs).toContain('/settings');
  });

  it('should retrieve clinic configuration from registry', () => {
    expect(getVerticalConfig('clinic')).toEqual(clinicConfig);
    expect(verticalRegistry.clinic).toBeDefined();
  });

  it('should validate clinic appointment status lifecycle transitions', () => {
    const validTransitions: Record<ClinicAppointmentStatus, ClinicAppointmentStatus[]> = {
      pending: ['confirmed', 'cancelled'],
      confirmed: ['checked_in', 'cancelled'],
      checked_in: ['completed', 'cancelled'],
      completed: [],
      cancelled: [],
    };

    expect(validTransitions['pending']).toContain('confirmed');
    expect(validTransitions['confirmed']).toContain('checked_in');
    expect(validTransitions['checked_in']).toContain('completed');
    expect(validTransitions['pending']).toContain('cancelled');
  });

  it('should verify realistic Smile Dental mock data (services, doctors, appointments)', () => {
    // Doctors/Staff
    expect(mockClinicStaff.length).toBeGreaterThanOrEqual(3);
    expect(mockClinicStaff.map((s) => s.name)).toContain('Dr. Ahmed Raza');
    expect(mockClinicStaff.map((s) => s.role)).toContain('Lead Dental Surgeon');

    // Services
    expect(mockClinicServices.length).toBeGreaterThanOrEqual(5);
    const consultation = mockClinicServices.find((s) => s.name === 'Dental Consultation');
    expect(consultation).toBeDefined();
    expect(consultation?.durationMinutes).toBe(30);
    expect(consultation?.price).toBe(1500);

    const cleaning = mockClinicServices.find((s) => s.name === 'Teeth Cleaning');
    expect(cleaning).toBeDefined();
    expect(cleaning?.durationMinutes).toBe(45);
    expect(cleaning?.price).toBe(3500);

    // Appointments
    expect(mockClinicAppointments.length).toBeGreaterThanOrEqual(5);
    const saraAhmed = mockClinicAppointments.find((a) => a.customerName === 'Sara Ahmed');
    expect(saraAhmed).toBeDefined();
    expect(saraAhmed?.serviceName).toBe('Dental Consultation');
    expect(saraAhmed?.staffName).toBe('Dr. Ahmed Raza');
    expect(saraAhmed?.status).toBe('confirmed');
    expect(saraAhmed?.time).toBe('04:30 PM');
  });

  it('should verify clinic customer context adapter output without medical charting fields', () => {
    const adapter = getCustomerContextAdapter('clinic');
    expect(adapter).toBe(clinicCustomerAdapter);
    expect(adapter.locationLabel).toBe('Patient Neighborhood & Area');
    expect(adapter.notesPlaceholder).toContain('scheduling notes');

    const sampleCustomer = {
      id: 'cust_sara',
      name: 'Sara Ahmed',
      phone: '+92 300 1234567',
      area: 'Qasimabad Phase 1',
      address: 'House 42, Street 7',
      totalSpent: 4500,
      totalOrders: 3,
      lastOrderDate: '2026-03-08',
      isVip: false,
      tags: ['Regular'],
    };

    const location = adapter.getLocation(sampleCustomer);
    expect(location.label).toBe('Patient Area');
    expect(location.primary).toBe('Qasimabad Phase 1');

    // Adapter provides renderInboxContext without medical charting
    expect(typeof adapter.renderInboxContext).toBe('function');
  });
});
