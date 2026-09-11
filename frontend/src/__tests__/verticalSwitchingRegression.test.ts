import { describe, it, expect, beforeEach } from 'vitest';
import { useWorkspaceStore } from '../store/workspace.store';
import { getVerticalConfig } from '../verticals/registry';
import { restaurantConfig } from '../verticals/restaurant/config';
import { salonConfig } from '../verticals/salon/config';
import { ecommerceConfig } from '../verticals/ecommerce/config';

describe('Vertical Switching Regression Test: Restaurant → Salon → Ecommerce → Restaurant → Ecommerce', () => {
  beforeEach(() => {
    // Reset to restaurant baseline before each test
    useWorkspaceStore.getState().setVertical('restaurant');
  });

  it('Phase 1: Baseline Restaurant Vertical', () => {
    const state = useWorkspaceStore.getState();
    expect(state.currentWorkspace.vertical).toBe('restaurant');
    expect(state.currentWorkspace.name).toBe('Burger House Hyd');
    expect(state.currentWorkspace.city).toBe('Hyderabad');

    const config = getVerticalConfig(state.currentWorkspace.vertical);
    expect(config.id).toBe('restaurant');
    expect(config.terminology.operationsLabel).toBe('Orders');
    expect(config.terminology.catalogLabel).toBe('Menu');

    const navHrefs = config.navItems.map((n) => n.href);
    // Restaurant operations
    expect(navHrefs).toContain('/orders');
    expect(navHrefs).toContain('/menu');
    // Must NOT have salon or ecommerce operations
    expect(navHrefs).not.toContain('/bookings');
    expect(navHrefs).not.toContain('/services');
    expect(navHrefs).not.toContain('/products');
    // Shared universal modules
    expect(navHrefs).toContain('/dashboard');
    expect(navHrefs).toContain('/customers');
    expect(navHrefs).toContain('/inbox');
    expect(navHrefs).toContain('/broadcast');
    expect(navHrefs).toContain('/analytics');
    expect(navHrefs).toContain('/knowledge');
    expect(navHrefs).toContain('/settings');
  });

  it('Phase 2: Transition to Salon Vertical', () => {
    useWorkspaceStore.getState().setVertical('salon');
    const state = useWorkspaceStore.getState();

    expect(state.currentWorkspace.vertical).toBe('salon');
    expect(state.currentWorkspace.name).toBe("King's Barber Studio");
    expect(state.currentWorkspace.city).toBe('Hyderabad');
    expect(state.currentWorkspace.area).toBe('Autobahn Road');

    const config = getVerticalConfig(state.currentWorkspace.vertical);
    expect(config.id).toBe('salon');
    expect(config.terminology.operationsLabel).toBe('Bookings');
    expect(config.terminology.catalogLabel).toBe('Services');
    expect(config.terminology.unitTerm).toBe('Slots');

    const navHrefs = config.navItems.map((n) => n.href);
    // Salon operations exposed
    expect(navHrefs).toContain('/bookings');
    expect(navHrefs).toContain('/services');
    // Restaurant & Ecommerce operations strictly hidden
    expect(navHrefs).not.toContain('/orders');
    expect(navHrefs).not.toContain('/menu');
    expect(navHrefs).not.toContain('/products');
    // Shared universal modules retained
    expect(navHrefs).toContain('/dashboard');
    expect(navHrefs).toContain('/customers');
    expect(navHrefs).toContain('/inbox');
    expect(navHrefs).toContain('/broadcast');
    expect(navHrefs).toContain('/analytics');
    expect(navHrefs).toContain('/knowledge');
    expect(navHrefs).toContain('/settings');
  });

  it('Phase 3: Transition to Ecommerce Vertical (UrbanCart)', () => {
    useWorkspaceStore.getState().setVertical('ecommerce');
    const state = useWorkspaceStore.getState();

    expect(state.currentWorkspace.vertical).toBe('ecommerce');
    expect(state.currentWorkspace.name).toBe('UrbanCart');
    expect(state.currentWorkspace.city).toBe('Hyderabad');
    expect(state.currentWorkspace.area).toBe('Qasimabad');
    expect(state.currentWorkspace.currency).toBe('PKR');

    const config = getVerticalConfig(state.currentWorkspace.vertical);
    expect(config.id).toBe('ecommerce');
    expect(config.terminology.operationsLabel).toBe('Orders');
    expect(config.terminology.catalogLabel).toBe('Products');
    expect(config.terminology.unitTerm).toBe('Items');

    const navHrefs = config.navItems.map((n) => n.href);
    // Ecommerce operations exposed
    expect(navHrefs).toContain('/orders');
    expect(navHrefs).toContain('/products');
    // Restaurant-only & Salon-only operations hidden
    expect(navHrefs).not.toContain('/menu');
    expect(navHrefs).not.toContain('/bookings');
    expect(navHrefs).not.toContain('/services');
    // Universal modules
    expect(navHrefs).toContain('/dashboard');
    expect(navHrefs).toContain('/customers');
    expect(navHrefs).toContain('/inbox');
    expect(navHrefs).toContain('/broadcast');
    expect(navHrefs).toContain('/analytics');
    expect(navHrefs).toContain('/knowledge');
    expect(navHrefs).toContain('/settings');
  });

  it('Phase 4: Transition to Clinic Vertical (Smile Dental)', () => {
    useWorkspaceStore.getState().setVertical('clinic');
    const state = useWorkspaceStore.getState();

    expect(state.currentWorkspace.vertical).toBe('clinic');
    expect(state.currentWorkspace.name).toBe('Smile Dental');
    expect(state.currentWorkspace.city).toBe('Hyderabad');
    expect(state.currentWorkspace.area).toBe('Qasimabad');
    expect(state.currentWorkspace.currency).toBe('PKR');

    const config = getVerticalConfig(state.currentWorkspace.vertical);
    expect(config.id).toBe('clinic');
    expect(config.terminology.operationsLabel).toBe('Appointments');
    expect(config.terminology.catalogLabel).toBe('Services');
    expect(config.terminology.unitTerm).toBe('Slots');

    const navHrefs = config.navItems.map((n) => n.href);
    // Clinic operations exposed
    expect(navHrefs).toContain('/appointments');
    expect(navHrefs).toContain('/services');
    // Forbidden operations hidden
    expect(navHrefs).not.toContain('/orders');
    expect(navHrefs).not.toContain('/menu');
    expect(navHrefs).not.toContain('/bookings');
    expect(navHrefs).not.toContain('/products');
    // Universal modules retained
    expect(navHrefs).toContain('/dashboard');
    expect(navHrefs).toContain('/customers');
    expect(navHrefs).toContain('/inbox');
    expect(navHrefs).toContain('/broadcast');
    expect(navHrefs).toContain('/analytics');
    expect(navHrefs).toContain('/knowledge');
    expect(navHrefs).toContain('/settings');
  });

  it('Phase 5: Transition to Agency Vertical (StudioFlow Agency)', () => {
    useWorkspaceStore.getState().setVertical('agency');
    const state = useWorkspaceStore.getState();

    expect(state.currentWorkspace.vertical).toBe('agency');
    expect(state.currentWorkspace.name).toBe('StudioFlow Agency');
    expect(state.currentWorkspace.city).toBe('Hyderabad');
    expect(state.currentWorkspace.area).toBe('Autobahn Road');
    expect(state.currentWorkspace.currency).toBe('PKR');

    const config = getVerticalConfig(state.currentWorkspace.vertical);
    expect(config.id).toBe('agency');
    expect(config.terminology.operationsLabel).toBe('Inquiries');
    expect(config.terminology.catalogLabel).toBe('Services');
    expect(config.terminology.unitTerm).toBe('Inquiries');

    const navHrefs = config.navItems.map((n) => n.href);
    // Agency operations exposed
    expect(navHrefs).toContain('/inquiries');
    expect(navHrefs).toContain('/services');
    // Forbidden operations hidden
    expect(navHrefs).not.toContain('/orders');
    expect(navHrefs).not.toContain('/menu');
    expect(navHrefs).not.toContain('/bookings');
    expect(navHrefs).not.toContain('/appointments');
    expect(navHrefs).not.toContain('/products');
    // Universal modules retained
    expect(navHrefs).toContain('/dashboard');
    expect(navHrefs).toContain('/customers');
    expect(navHrefs).toContain('/inbox');
    expect(navHrefs).toContain('/broadcast');
    expect(navHrefs).toContain('/analytics');
    expect(navHrefs).toContain('/knowledge');
    expect(navHrefs).toContain('/settings');
  });

  it('Phase 6: Transition to Other Vertical (PrimeFix Services)', () => {
    useWorkspaceStore.getState().setVertical('other');
    const state = useWorkspaceStore.getState();

    expect(state.currentWorkspace.vertical).toBe('other');
    expect(state.currentWorkspace.name).toBe('PrimeFix Services');
    expect(state.currentWorkspace.city).toBe('Hyderabad');
    expect(state.currentWorkspace.area).toBe('Latifabad');
    expect(state.currentWorkspace.currency).toBe('PKR');

    const config = getVerticalConfig(state.currentWorkspace.vertical);
    expect(config.id).toBe('other');
    expect(config.terminology.operationsLabel).toBe('Inquiries');
    expect(config.terminology.catalogLabel).toBe('Services');
    expect(config.terminology.unitTerm).toBe('Inquiries');

    const navHrefs = config.navItems.map((n) => n.href);
    // Other operations exposed
    expect(navHrefs).toContain('/inquiries');
    expect(navHrefs).toContain('/services');
    // Forbidden operations hidden
    expect(navHrefs).not.toContain('/orders');
    expect(navHrefs).not.toContain('/menu');
    expect(navHrefs).not.toContain('/bookings');
    expect(navHrefs).not.toContain('/appointments');
    expect(navHrefs).not.toContain('/products');
    // Universal modules retained
    expect(navHrefs).toContain('/dashboard');
    expect(navHrefs).toContain('/customers');
    expect(navHrefs).toContain('/inbox');
    expect(navHrefs).toContain('/broadcast');
    expect(navHrefs).toContain('/analytics');
    expect(navHrefs).toContain('/knowledge');
    expect(navHrefs).toContain('/settings');
  });

  it('Phase 7: Switch back to Restaurant Vertical without state leakage', () => {
    useWorkspaceStore.getState().setVertical('other');
    useWorkspaceStore.getState().setVertical('restaurant');
    const state = useWorkspaceStore.getState();

    expect(state.currentWorkspace.vertical).toBe('restaurant');
    expect(state.currentWorkspace.name).toBe('Burger House Hyd');
    expect(state.currentWorkspace.city).toBe('Hyderabad');
    expect(state.currentWorkspace.area).toBe('Latifabad Unit 7');

    const config = getVerticalConfig(state.currentWorkspace.vertical);
    expect(config.id).toBe('restaurant');
    expect(config.terminology.operationsLabel).toBe('Orders');
    expect(config.terminology.catalogLabel).toBe('Menu');

    const navHrefs = config.navItems.map((n) => n.href);
    expect(navHrefs).toContain('/orders');
    expect(navHrefs).toContain('/menu');
    expect(navHrefs).not.toContain('/products');
    expect(navHrefs).not.toContain('/bookings');
    expect(navHrefs).not.toContain('/appointments');
    expect(navHrefs).not.toContain('/inquiries');
    expect(navHrefs).not.toContain('/services');
  });

  it('Phase 8: Seamless complete round-trip across all 6 verticals (Restaurant → Salon → Ecommerce → Clinic → Agency → Other → Restaurant)', () => {
    const store = useWorkspaceStore.getState();

    // 1. Restaurant
    store.setVertical('restaurant');
    expect(useWorkspaceStore.getState().currentWorkspace.vertical).toBe('restaurant');
    expect(useWorkspaceStore.getState().currentWorkspace.name).toBe('Burger House Hyd');

    // 2. Salon
    store.setVertical('salon');
    expect(useWorkspaceStore.getState().currentWorkspace.vertical).toBe('salon');
    expect(useWorkspaceStore.getState().currentWorkspace.name).toBe("King's Barber Studio");

    // 3. Ecommerce
    store.setVertical('ecommerce');
    expect(useWorkspaceStore.getState().currentWorkspace.vertical).toBe('ecommerce');
    expect(useWorkspaceStore.getState().currentWorkspace.name).toBe('UrbanCart');

    // 4. Clinic
    store.setVertical('clinic');
    expect(useWorkspaceStore.getState().currentWorkspace.vertical).toBe('clinic');
    expect(useWorkspaceStore.getState().currentWorkspace.name).toBe('Smile Dental');

    // 5. Agency
    store.setVertical('agency');
    expect(useWorkspaceStore.getState().currentWorkspace.vertical).toBe('agency');
    expect(useWorkspaceStore.getState().currentWorkspace.name).toBe('StudioFlow Agency');

    // 6. Other
    store.setVertical('other');
    expect(useWorkspaceStore.getState().currentWorkspace.vertical).toBe('other');
    expect(useWorkspaceStore.getState().currentWorkspace.name).toBe('PrimeFix Services');

    // 7. Back to Restaurant
    store.setVertical('restaurant');
    expect(useWorkspaceStore.getState().currentWorkspace.vertical).toBe('restaurant');
    expect(useWorkspaceStore.getState().currentWorkspace.name).toBe('Burger House Hyd');
  });

  it('Capability Guard logic: correctly discriminates vertical-restricted operations across 6 verticals', () => {
    const isRouteAllowed = (route: string, vertical: 'restaurant' | 'salon' | 'ecommerce' | 'clinic' | 'agency' | 'other') => {
      const config = getVerticalConfig(vertical);
      if (route === '/orders') return config.capabilities.includes('orders');
      if (route === '/menu') return config.capabilities.includes('menu');
      if (route === '/products') return config.capabilities.includes('products');
      if (route === '/bookings') return config.capabilities.includes('bookings');
      if (route === '/appointments') return config.capabilities.includes('appointments');
      if (route === '/inquiries') return config.capabilities.includes('inquiries');
      if (route === '/services') return config.capabilities.includes('services');
      return true; // universal routes
    };

    // Restaurant mode
    expect(isRouteAllowed('/orders', 'restaurant')).toBe(true);
    expect(isRouteAllowed('/menu', 'restaurant')).toBe(true);
    expect(isRouteAllowed('/products', 'restaurant')).toBe(false);
    expect(isRouteAllowed('/bookings', 'restaurant')).toBe(false);
    expect(isRouteAllowed('/appointments', 'restaurant')).toBe(false);
    expect(isRouteAllowed('/inquiries', 'restaurant')).toBe(false);
    expect(isRouteAllowed('/services', 'restaurant')).toBe(false);

    // Salon mode
    expect(isRouteAllowed('/bookings', 'salon')).toBe(true);
    expect(isRouteAllowed('/services', 'salon')).toBe(true);
    expect(isRouteAllowed('/orders', 'salon')).toBe(false);
    expect(isRouteAllowed('/menu', 'salon')).toBe(false);
    expect(isRouteAllowed('/products', 'salon')).toBe(false);
    expect(isRouteAllowed('/appointments', 'salon')).toBe(false);
    expect(isRouteAllowed('/inquiries', 'salon')).toBe(false);

    // Ecommerce mode
    expect(isRouteAllowed('/orders', 'ecommerce')).toBe(true);
    expect(isRouteAllowed('/products', 'ecommerce')).toBe(true);
    expect(isRouteAllowed('/menu', 'ecommerce')).toBe(false);
    expect(isRouteAllowed('/bookings', 'ecommerce')).toBe(false);
    expect(isRouteAllowed('/appointments', 'ecommerce')).toBe(false);
    expect(isRouteAllowed('/inquiries', 'ecommerce')).toBe(false);
    expect(isRouteAllowed('/services', 'ecommerce')).toBe(false);

    // Clinic mode
    expect(isRouteAllowed('/appointments', 'clinic')).toBe(true);
    expect(isRouteAllowed('/services', 'clinic')).toBe(true);
    expect(isRouteAllowed('/orders', 'clinic')).toBe(false);
    expect(isRouteAllowed('/menu', 'clinic')).toBe(false);
    expect(isRouteAllowed('/products', 'clinic')).toBe(false);
    expect(isRouteAllowed('/bookings', 'clinic')).toBe(false);
    expect(isRouteAllowed('/inquiries', 'clinic')).toBe(false);

    // Agency mode
    expect(isRouteAllowed('/inquiries', 'agency')).toBe(true);
    expect(isRouteAllowed('/services', 'agency')).toBe(true);
    expect(isRouteAllowed('/orders', 'agency')).toBe(false);
    expect(isRouteAllowed('/menu', 'agency')).toBe(false);
    expect(isRouteAllowed('/products', 'agency')).toBe(false);
    expect(isRouteAllowed('/bookings', 'agency')).toBe(false);
    expect(isRouteAllowed('/appointments', 'agency')).toBe(false);

    // Other mode
    expect(isRouteAllowed('/inquiries', 'other')).toBe(true);
    expect(isRouteAllowed('/services', 'other')).toBe(true);
    expect(isRouteAllowed('/orders', 'other')).toBe(false);
    expect(isRouteAllowed('/menu', 'other')).toBe(false);
    expect(isRouteAllowed('/products', 'other')).toBe(false);
    expect(isRouteAllowed('/bookings', 'other')).toBe(false);
    expect(isRouteAllowed('/appointments', 'other')).toBe(false);

    // Universal routes always allowed
    expect(isRouteAllowed('/dashboard', 'other')).toBe(true);
    expect(isRouteAllowed('/customers', 'other')).toBe(true);
    expect(isRouteAllowed('/inbox', 'other')).toBe(true);
    expect(isRouteAllowed('/broadcast', 'other')).toBe(true);
    expect(isRouteAllowed('/analytics', 'other')).toBe(true);
    expect(isRouteAllowed('/knowledge', 'other')).toBe(true);
    expect(isRouteAllowed('/settings', 'other')).toBe(true);
  });
});
